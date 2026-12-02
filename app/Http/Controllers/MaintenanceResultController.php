<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreMaintenanceResultRequest;
use App\Models\MaintenanceOrder;
use App\Models\MaintenanceResult;
use App\Models\Part;
use App\Models\RepairRequest;
use App\Services\AttachmentUploader;
use App\Services\AuditLogger;
use App\Services\NgToRepairService;
use App\Services\PartStockService;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MaintenanceResultController extends Controller
{
    /**
     * 保養結果回報表單（第 2 週任務）。
     */
    public function create(MaintenanceOrder $maintenanceOrder): View|RedirectResponse
    {
        // 先確認這張工單是不是自己看得到的，不然從導向就能猜出別人工單的狀態。
        abort_unless($maintenanceOrder->isVisibleTo(request()->user()), 403, '這張保養工單不是指派給你的。');

        // 已經回報過（例如按上一頁又重按、開了兩個分頁）：導回工單頁並用中文說明，不要出現英文錯誤頁。
        if ($maintenanceOrder->status === MaintenanceOrder::STATUS_ABORTED) {
            return redirect()->route('maintenance-orders.show', $maintenanceOrder)->with('error', '這張保養工單已因設備淘汰中止，不能回報保養結果。');
        }
        if ($maintenanceOrder->result()->exists() || $maintenanceOrder->status === MaintenanceOrder::STATUS_COMPLETED) {
            return redirect()->route('maintenance-orders.show', $maintenanceOrder)->with('error', '這張工單已經回報過保養結果了。');
        }
        // 只有負責人與保養管理者可以回報。
        abort_unless($maintenanceOrder->canBeReportedBy(request()->user()), 403, '這張工單不是指派給你的，只有負責人與保養管理者可以回報。');

        // 保養用料選單：列出全部零件（沒有庫存的顯示庫存 0、不能選），和維修紀錄的選法相同。
        $parts = Part::query()->orderBy('id')->get();

        return view('maintenance_results.create', ['order' => $maintenanceOrder, 'parts' => $parts]);
    }

    /**
     * 保養結果詳細頁（第 3 週任務 3）：原本結果只以卡片形式嵌在工單詳細頁裡，
     * 這裡補一個獨立的詳細頁，之後附件共用機制正式納入時，就在這個頁面上顯示附件，
     * 不用再改工單詳細頁。
     */
    public function show(MaintenanceOrder $maintenanceOrder): View
    {
        abort_unless($maintenanceOrder->isVisibleTo(request()->user()), 403, '這張保養工單不是指派給你的。');
        abort_unless($maintenanceOrder->result()->exists(), 404);

        $maintenanceOrder->load(['result.partUsages.part', 'result.attachments', 'maintenancePlan']);

        return view('maintenance_results.show', ['order' => $maintenanceOrder, 'result' => $maintenanceOrder->result]);
    }

    /**
     * 儲存保養結果，並將工單標記為已完成；若結果為 NG，交給 NgToRepairService 轉報修。
     */
    public function store(StoreMaintenanceResultRequest $request, MaintenanceOrder $maintenanceOrder, NgToRepairService $ngToRepairService, PartStockService $stock, AttachmentUploader $attachmentUploader): RedirectResponse
    {
        abort_unless($maintenanceOrder->isVisibleTo($request->user()), 403, '這張保養工單不是指派給你的。');

        if ($maintenanceOrder->status === MaintenanceOrder::STATUS_ABORTED) {
            return redirect()->route('maintenance-orders.show', $maintenanceOrder)->with('error', '這張保養工單已因設備淘汰中止，不能回報保養結果。');
        }
        if ($maintenanceOrder->result()->exists() || $maintenanceOrder->status === MaintenanceOrder::STATUS_COMPLETED) {
            return redirect()->route('maintenance-orders.show', $maintenanceOrder)->with('error', '這張工單已經回報過保養結果了。');
        }
        abort_unless($maintenanceOrder->canBeReportedBy($request->user()), 403, '這張工單不是指派給你的，只有負責人與保養管理者可以回報。');

        $validated = $request->validated();
        $partUsages = $validated['part_usages'] ?? [];
        unset($validated['part_usages'], $validated['attachments']);

        // 保養結果、用料扣庫存、工單完成放在同一個交易：任何一個零件庫存不足，整筆都不會寫入。
        $result = DB::transaction(function () use ($validated, $partUsages, $request, $maintenanceOrder, $stock, $attachmentUploader) {
            // 先鎖住工單再確認一次：兩個人同時回報、或回報時剛好被取消，只有一邊會成功。
            $locked = MaintenanceOrder::query()->whereKey($maintenanceOrder->id)->lockForUpdate()->first();
            if (! $locked || $locked->isFinal() || $locked->result()->exists()) {
                return null;
            }

            $result = MaintenanceResult::create([
                ...$validated,
                'executed_by' => $request->user()->id,   // 執行人 = 登入帳號（外鍵 users.id），不能自己亂填
                'maintenance_order_id' => $maintenanceOrder->id,
            ]);

            foreach ($partUsages as $index => $usage) {
                if (empty($usage['part_id'])) {
                    continue;   // 空白列代表沒有選零件
                }

                $part = Part::query()->findOrFail((int) $usage['part_id']);

                // 依先進先出扣庫存；跨批次時一批建立一列用料明細。
                try {
                    $allocations = $stock->consume($part, (int) $usage['quantity']);
                } catch (DomainException $exception) {
                    throw ValidationException::withMessages(["part_usages.{$index}.quantity" => $exception->getMessage()]);
                }

                foreach ($allocations as $allocation) {
                    $result->partUsages()->create(['part_id' => $part->id, ...$allocation]);
                }

                // 依日期重新計算先進先出（執行時間比較早時可能改扣更早的批次）；會讓某一筆當時庫存不足就整筆擋下。
                try {
                    $stock->rebuild($part);
                } catch (DomainException $exception) {
                    throw ValidationException::withMessages(["part_usages.{$index}.quantity" => $exception->getMessage()]);
                }
            }

            // 附件（保養前後照片等）：和報修共用同一個上傳服務與限制（最多 5 個、加起來 5 MB）。
            if ($request->hasFile('attachments')) {
                $attachmentUploader->storeMany($result, $request->file('attachments'));
            }

            $maintenanceOrder->update(['status' => MaintenanceOrder::STATUS_COMPLETED]);

            return $result;
        }, 3);

        if ($result === null) {
            $message = '這張工單剛剛已經被回報或取消，這次沒有重複寫入。';

            return $maintenanceOrder->fresh()?->trashed() === false
                ? redirect()->route('maintenance-orders.show', $maintenanceOrder)->with('error', $message)
                : redirect()->route('maintenance-orders.index')->with('error', $message);
        }

        // 做完的是計畫目前這一期：下次到期日往後推一個週期，排程才會每個週期自動產生下一張工單。
        $maintenanceOrder->maintenancePlan?->advanceDueDateAfter($maintenanceOrder);

        $ngToRepairService->convert($result);

        $result->refresh();

        AuditLogger::log('created', $result, ['result' => $result->result, 'maintenance_order_id' => $maintenanceOrder->id], '回報保養結果：工單 ' . $maintenanceOrder->displayNumber() . '，結果 ' . ($result->isNg() ? 'NG' : 'OK'));

        if (! $result->isNg()) {
            $status = '保養結果已回報為 OK，工單已完成';
        } elseif ($result->ng_conversion_status === MaintenanceResult::NG_CONVERSION_CONVERTED) {
            $status = '保養結果已回報為 NG，已自動建立報修單（編號 #'.$result->repair_request_id.'）' . (request()->user()->can('view', RepairRequest::find($result->repair_request_id)) ? '，請至報修看板追蹤' : '，由管理人員後續處理');
        } elseif ($result->ng_conversion_status === MaintenanceResult::NG_CONVERSION_NOT_APPLICABLE) {
            // 設備已淘汰或停用：不能再報修，所以沒有建報修單（工單畫面會說明原因）。
            $status = '保養結果已回報為 NG，但設備已淘汰或停用，不建立報修單';
        } else {
            $status = '保養結果已回報為 NG，已標記待轉報修，請由報修頁手動建立報修單';
        }

        return redirect()->route('maintenance-orders.show', $maintenanceOrder)->with('success', $status);
    }
}
