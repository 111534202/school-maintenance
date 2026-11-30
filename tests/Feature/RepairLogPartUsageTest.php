<?php

namespace Tests\Feature;

use App\Models\Part;
use App\Models\RepairLog;
use App\Models\RepairPartUsage;
use App\Models\RepairRequest;
use App\Services\RepairRequestWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithRolesAndUsers;
use Tests\TestCase;

class RepairLogPartUsageTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithRolesAndUsers;

    protected function setUp(): void
    {
        parent::setUp();

        // 使用系統管理員登入，避免測試被權限擋下。
        $this->loginAsAnyUser();
    }

    /**
     * 建立一張已進入「處理中」狀態的報修單。
     *
     * 工作流程必須是 assigned -> in_progress，
     * 不能直接將 pending 當成可填寫維修紀錄的案件。
     */
    private function makeInProgressRequest(): RepairRequest
    {
        $repairRequest = RepairRequest::factory()->create([
            'status' => 'assigned',
            'created_at' => '2026-10-01 08:00:00',   // 維修時間（2026-10-12）要晚於報修送出的時間
        ]);

        app(RepairRequestWorkflow::class)->start($repairRequest);

        return $repairRequest->fresh();
    }

    /**
     * 建立測試零件。
     */
    private function makePart(int $stock): Part
    {
        return Part::create([
            'name' => '測試 HDMI 線',
            'specification' => '2 公尺',
            'unit_price' => 150,
            'current_stock' => $stock,
            'safety_stock' => 1,
        ]);
    }

    /**
     * 共用一份有效的維修紀錄表單資料。
     */
    private function validPayload(array $overrides = []): array
    {
        return array_replace([
            'no_device_code' => 1,   // 報修單沒有設備：勾「此設備沒有編號」（維修紀錄的設備規則）
            'cause' => '測試故障原因',
            'resolution' => '測試維修處理方式',
            'started_at' => '2026-10-12T09:00',
            'ended_at' => '2026-10-12T10:00',
            'parts_used_note' => null,
        ], $overrides);
    }

    /**
     * 正常使用零件時，應建立紀錄與明細、扣除庫存並進入待驗收。
     */
    public function test_submitting_repair_log_records_part_usage_and_deducts_stock(): void
    {
        $repairRequest = $this->makeInProgressRequest();
        $part = $this->makePart(10);

        $response = $this->post(
            route('repair-logs.store', $repairRequest),
            $this->validPayload([
                'part_usages' => [
                    ['part_id' => $part->id, 'quantity' => 3],
                ],
            ])
        );

        $response->assertRedirect(route('repairs.show', $repairRequest));
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('repair_logs', [
            'repair_request_id' => $repairRequest->id,
        ]);

        $repairLog = RepairLog::query()
            ->where('repair_request_id', $repairRequest->id)
            ->sole();

        $this->assertDatabaseHas('repair_part_usages', [
            'repair_log_id' => $repairLog->id,
            'part_id' => $part->id,
            'quantity' => 3,
        ]);

        $this->assertSame(
            7,
            (int) $part->fresh()->current_stock
        );

        $this->assertSame(
            'pending_review',
            $repairRequest->fresh()->status->value
        );
    }

    /**
    * 建立維修用料明細時，應保存當下的單價快照。
    */
    public function test_repair_part_usage_preserves_unit_price_snapshot(): void
    {
        $repairRequest = $this->makeInProgressRequest();
        $part = $this->makePart(10);

        // 記錄維修時，零件只有一批期初庫存，單價 150 元（makePart 建立）。

        $response = $this->post(
            route('repair-logs.store', $repairRequest),
            $this->validPayload([
                'part_usages' => [
                    ['part_id' => $part->id, 'quantity' => 3],
                ],
            ])
        );

        $response->assertRedirect(route('repairs.show', $repairRequest));

        $repairLog = RepairLog::query()
            ->where('repair_request_id', $repairRequest->id)
            ->sole();

        $usage = RepairPartUsage::query()
            ->where('repair_log_id', $repairLog->id)
            ->sole();

        // 明細應保存使用當下的單價，而不是只依賴零件目前的價格。
        $this->assertSame(150, (int) $usage->unit_price);

        // 之後用 200 元進貨新的一批，舊維修用料明細仍應是 150 元。
        app(\App\Services\PartStockService::class)->receive($part, [
            'purchase_date' => now()->toDateString(), 'vendor_name' => '測試廠商', 'quantity' => 5, 'unit_price' => 200, 'note' => null,
        ]);

        $this->assertSame(200, (int) $part->purchases()->latest('id')->value('unit_price'));
        $this->assertSame(150, (int) $usage->fresh()->unit_price);
    }

    /**
     * 一次用料跨兩個採購批次（先進先出）時，同一筆維修紀錄會有兩列同零件的明細，不能被唯一鍵擋掉。
     * 重現：期初 10 條（150 元）＋進貨 10 條（10 元），先用 2 條，第二次再用 15 條 → 8 條 150 元＋7 條 10 元。
     */
    public function test_usage_spanning_two_batches_is_split_into_two_rows(): void
    {
        $part = $this->makePart(10);
        app(\App\Services\PartStockService::class)->receive($part, [
            // 依日期計算先進先出：這一批要在維修日期（2026-10-12）以前買進才能扣。
            'purchase_date' => '2026-10-01', 'vendor_name' => '測試廠商', 'quantity' => 10, 'unit_price' => 10, 'note' => null,
        ]);

        $first = $this->makeInProgressRequest();
        $this->post(route('repair-logs.store', $first), $this->validPayload([
            'part_usages' => [['part_id' => $part->id, 'quantity' => 2]],
        ]))->assertRedirect(route('repairs.show', $first));

        $second = $this->makeInProgressRequest();
        $this->post(route('repair-logs.store', $second), $this->validPayload([
            'part_usages' => [['part_id' => $part->id, 'quantity' => 15]],
        ]))->assertRedirect(route('repairs.show', $second));

        $log = RepairLog::query()->where('repair_request_id', $second->id)->sole();
        $rows = RepairPartUsage::query()->where('repair_log_id', $log->id)->orderBy('id')->get();

        $this->assertSame([8, 7], $rows->pluck('quantity')->map(fn ($q) => (int) $q)->all());
        $this->assertSame([150, 10], $rows->pluck('unit_price')->map(fn ($p) => (int) $p)->all());
        $this->assertSame(3, (int) $part->fresh()->current_stock);
    }

    /**
     * 庫存不足時，整筆交易都應回滾。
     */
    public function test_insufficient_stock_rolls_back_repair_log_usage_and_status_change(): void
    {
        $repairRequest = $this->makeInProgressRequest();
        $part = $this->makePart(2);

        $response = $this->post(
            route('repair-logs.store', $repairRequest),
            $this->validPayload([
                'part_usages' => [
                    ['part_id' => $part->id, 'quantity' => 3],
                ],
            ])
        );

        $response->assertSessionHasErrors('part_usages.0.quantity');

        $this->assertDatabaseMissing('repair_logs', [
            'repair_request_id' => $repairRequest->id,
        ]);

        $this->assertDatabaseCount('repair_part_usages', 0);

        $this->assertSame(
            2,
            (int) $part->fresh()->current_stock
        );

        $this->assertSame(
            'in_progress',
            $repairRequest->fresh()->status->value
        );
    }

    /**
     * 沒有使用零件時，仍可正常提交維修紀錄。
     */
    public function test_repair_log_can_be_submitted_without_part_usage(): void
    {
        $repairRequest = $this->makeInProgressRequest();
        $part = $this->makePart(10);

        $response = $this->post(
            route('repair-logs.store', $repairRequest),
            $this->validPayload()
        );

        $response->assertRedirect(route('repairs.show', $repairRequest));
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('repair_logs', [
            'repair_request_id' => $repairRequest->id,
        ]);

        $this->assertDatabaseCount('repair_part_usages', 0);

        $this->assertSame(
            10,
            (int) $part->fresh()->current_stock
        );

        $this->assertSame(
            'pending_review',
            $repairRequest->fresh()->status->value
        );
    }

    /**
     * 必填欄位驗證失敗時，不應建立紀錄或扣除庫存。
     */
    public function test_invalid_repair_log_form_does_not_create_log_or_deduct_stock(): void
    {
        $repairRequest = $this->makeInProgressRequest();
        $part = $this->makePart(10);

        $response = $this->post(
            route('repair-logs.store', $repairRequest),
            $this->validPayload([
                'cause' => '',
                'part_usages' => [
                    ['part_id' => $part->id, 'quantity' => 3],
                ],
            ])
        );

        $response->assertSessionHasErrors('cause');

        $this->assertDatabaseMissing('repair_logs', [
            'repair_request_id' => $repairRequest->id,
        ]);

        $this->assertDatabaseCount('repair_part_usages', 0);

        $this->assertSame(
            10,
            (int) $part->fresh()->current_stock
        );

        $this->assertSame(
            'in_progress',
            $repairRequest->fresh()->status->value
        );
    }

    /**
     * 重複選取同一個零件時，應驗證失敗且不扣庫存。
     */
    public function test_duplicate_part_selection_is_rejected_without_deducting_stock(): void
    {
        $repairRequest = $this->makeInProgressRequest();
        $part = $this->makePart(10);

        $response = $this->post(
            route('repair-logs.store', $repairRequest),
            $this->validPayload([
                'part_usages' => [
                    ['part_id' => $part->id, 'quantity' => 2],
                    ['part_id' => $part->id, 'quantity' => 3],
                ],
            ])
        );

        $response->assertSessionHasErrors('part_usages.1.part_id');

        $this->assertDatabaseMissing('repair_logs', [
            'repair_request_id' => $repairRequest->id,
        ]);

        $this->assertDatabaseCount('repair_part_usages', 0);
        $this->assertSame(10, (int) $part->fresh()->current_stock);
        $this->assertSame(
            'in_progress',
            $repairRequest->fresh()->status->value
        );
    }

    /**
     * 使用數量為 0 時，不應建立紀錄或扣除庫存。
     */
    public function test_zero_part_quantity_is_rejected_without_deducting_stock(): void
    {
        $repairRequest = $this->makeInProgressRequest();
        $part = $this->makePart(10);

        $response = $this->post(
            route('repair-logs.store', $repairRequest),
            $this->validPayload([
                'part_usages' => [
                    ['part_id' => $part->id, 'quantity' => 0],
                ],
            ])
        );

        $response->assertSessionHasErrors('part_usages.0.quantity');

        $this->assertDatabaseMissing('repair_logs', [
            'repair_request_id' => $repairRequest->id,
        ]);

        $this->assertDatabaseCount('repair_part_usages', 0);
        $this->assertSame(10, (int) $part->fresh()->current_stock);
        $this->assertSame(
            'in_progress',
            $repairRequest->fresh()->status->value
        );
    }

    /**
     * 負數使用量時，不應建立紀錄或扣除庫存。
     */
    public function test_negative_part_quantity_is_rejected_without_deducting_stock(): void
    {
        $repairRequest = $this->makeInProgressRequest();
        $part = $this->makePart(10);

        $response = $this->post(
            route('repair-logs.store', $repairRequest),
            $this->validPayload([
                'part_usages' => [
                    ['part_id' => $part->id, 'quantity' => -1],
                ],
            ])
        );

        $response->assertSessionHasErrors('part_usages.0.quantity');

        $this->assertDatabaseMissing('repair_logs', [
            'repair_request_id' => $repairRequest->id,
        ]);

        $this->assertDatabaseCount('repair_part_usages', 0);
        $this->assertSame(10, (int) $part->fresh()->current_stock);
        $this->assertSame(
            'in_progress',
            $repairRequest->fresh()->status->value
        );
    }

    /**
     * 不存在的零件 ID 應被拒絕，且不得留下維修紀錄。
     */
    public function test_nonexistent_part_is_rejected_without_deducting_stock(): void
    {
        $repairRequest = $this->makeInProgressRequest();
        $part = $this->makePart(10);
        $nonexistentPartId = ((int) Part::query()->max('id')) + 1000;

        $response = $this->post(
            route('repair-logs.store', $repairRequest),
            $this->validPayload([
                'part_usages' => [
                    ['part_id' => $nonexistentPartId, 'quantity' => 1],
                ],
            ])
        );

        $response->assertSessionHasErrors('part_usages.0.part_id');

        $this->assertDatabaseMissing('repair_logs', [
            'repair_request_id' => $repairRequest->id,
        ]);

        $this->assertDatabaseCount('repair_part_usages', 0);
        $this->assertSame(10, (int) $part->fresh()->current_stock);
        $this->assertSame(
            'in_progress',
            $repairRequest->fresh()->status->value
        );
    }

/**
     * 尚未開始處理的案件，不應開放填寫維修紀錄。
     */
    public function test_repair_log_form_is_not_available_before_work_starts(): void
    {
        $repairRequest = RepairRequest::factory()->create([
            'status' => 'assigned',
        ]);

        $response = $this->get(
            route('repair-logs.create', $repairRequest)
        );

        $response->assertRedirect(route('repairs.show', $repairRequest));
        $response->assertSessionHas('error');
    }

    /**
     * 案件進入處理中後，應可以開啟維修紀錄表單。
     */
    public function test_repair_log_form_is_available_while_in_progress(): void
    {
        $repairRequest = $this->makeInProgressRequest();

        $response = $this->get(
            route('repair-logs.create', $repairRequest)
        );

        $response->assertOk();
    }

    /**
     * 維修紀錄表單：標題改為「零件使用明細」；零件選單列出全部零件，沒有庫存的也會出現（庫存 0、不能選）。
     */
    public function test_repair_log_form_lists_every_part_including_out_of_stock_ones(): void
    {
        $repairRequest = $this->makeInProgressRequest();
        $inStock = $this->makePart(5);
        $empty = $this->makePart(0);

        $this->get(route('repair-logs.create', $repairRequest))
            ->assertOk()
            ->assertSee('零件使用明細')
            ->assertSee('尚未新增使用紀錄')
            ->assertSee('新增使用紀錄')
            ->assertSee($inStock->part_code)
            ->assertSee($empty->part_code)
            ->assertSee('"stock":0', false);
    }
}
