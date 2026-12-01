<?php

// 命名空間：這個類別所在的位置，要跟資料夾路徑對得上。
namespace App\Http\Controllers;

use App\Enums\RepairRequestStatus;                // 報修單狀態列舉（算「進行中的報修單」時要排除已結案）
use App\Http\Controllers\Concerns\ExportsList;      // 列表「匯出 Excel」共用流程（先預覽、勾選欄位與資料）
use App\Support\DeviceExportColumns;             // 設備清單匯出的欄位
use App\Models\Classroom;                         // 教室資料表的模型
use App\Models\Device;                            // 設備資料表的模型
use App\Models\DeviceCategory;                    // 設備類別資料表的模型
use App\Models\MaintenanceOrder;
use App\Models\MaintenancePlan;
use App\Services\AuditLogger;                     // 共用的操作紀錄寫入工具
use App\Services\DeviceStatusService;             // 統一處理「設備狀態變更」的服務（會同步教室異常旗標與操作紀錄）
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;                      // 這一次瀏覽器送來的請求
use Illuminate\Validation\Rule;
use SimpleSoftwareIO\QrCode\Facades\QrCode;       // 產生 QR Code 圖片的套件

/**
 * 設備主檔：列表／篩選、新增、檢視、編輯、停用、產生 QR Code（需要 devices.manage 權限，見 routes/web.php）。
 *
 * 重點觀念：設備的「狀態」與「核心設備」旗標不要直接改資料表欄位，
 * 一律透過 DeviceStatusService，這樣才會自動寫操作紀錄、並更新教室的「設備異常」標記。
 *
 * 【Controller 基本觀念】請先看 UserController.php 檔頭；每個 public 方法對應一個網址動作。
 * 【想新增設備欄位】migration 加欄位 → Models/Device.php 的 $fillable → 本檔 validated() 加規則
 *   → resources/views/devices/_form.blade.php 加輸入框、show.blade.php 加顯示。
 */
class DeviceController extends Controller
{
    use ExportsList;

    /** QR 貼紙一次最多印幾張（A4 每頁 24 張，10 頁）。 */
    private const QR_SHEET_LIMIT = 240;

    /** 設備列表（GET /devices）：可依關鍵字、教室、類別、狀態、是否異常篩選，每頁 15 筆。主控台的圖表點擊與教室主檔的連結也會帶參數過來。 */
    public function index(Request $request)
    {
        $user = $request->user();

        // with(...)：順便查好類別與教室，畫面顯示名稱時不用每台設備再多查一次。
        $devices = Device::with(['category', 'classroom'])
            // withCount：算出每台設備「進行中的報修單」數（不含已結案，且只算這位用戶看得到的案件），
            // 列表上顯示並連到報修看板（?device_id=）。
            ->withCount(['repairRequests as open_repairs_count' => fn ($repairs) => $repairs
                ->visibleOnBoard($user)
                ->whereIn('status', RepairRequestStatus::openValues())])
            // 近 N 天報修次數（不分狀態；日期從 N 天前的 00:00 起算，和徽章連到報修看板的「新增日期」篩選同一個定義；
            // 只算這位用戶看得到的案件，點進去的列表筆數才會和徽章一致）：達到 Device::REPEAT_REPAIR_THRESHOLD 就是「重複報修」。
            ->withCount(['repairRequests as recent_repairs_count' => fn ($repairs) => $repairs
                ->visibleOnBoard($user)
                ->where('created_at', '>=', now()->subDays(Device::REPEAT_REPAIR_DAYS)->startOfDay())])
            // 已停用的設備（軟刪除）也直接列在主檔，不用先篩選「停用」才看得到；列上有「還原」可以取消停用。
            ->withTrashed()
            ->tap(fn ($query) => $this->applyFilters($query, $request))
            ->orderBy('device_code')   // 依設備編號排序
            ->paginate(15)
            ->withQueryString();       // 換頁時保留篩選條件

        // 篩選列的下拉選單：所有教室、所有設備類別。
        $classrooms = Classroom::orderBy('classroom_code')->get();
        $categories = DeviceCategory::orderBy('name')->get();

        $chart = \App\Services\MasterCharts::deviceStatus();   // 頁首「統計圖表」按鈕的圖表資料
        // 右下角「匯出 Excel」預覽視窗：目前篩選條件下的設備（最多列 500 筆）。
        $exportDevices = $this->exportQuery($request)->limit(500)->get();
        // 右下角「列印 QR 貼紙」預覽視窗：同樣的篩選條件，但已停用、已淘汰的設備不印（最多 QR_SHEET_LIMIT 台）。
        // 總筆數也只算能印的（不含已停用、已淘汰），預覽的「共 N 筆」才會跟清單一致。
        $qrQuery = Device::with(['category', 'classroom'])->orderBy('device_code')->where('status', '!=', 'retired');
        $this->applyFilters($qrQuery, $request);
        $qrTotal = (clone $qrQuery)->count();
        $qrDevices = $qrQuery->limit(self::QR_SHEET_LIMIT)->get();
        $qrLimit = self::QR_SHEET_LIMIT;

        return view('devices.index', compact('devices', 'classrooms', 'categories', 'chart', 'exportDevices', 'qrDevices', 'qrTotal', 'qrLimit'));
    }

    /**
     * 設備列表與「QR 貼紙列印」共用的篩選條件（關鍵字、教室、類別、狀態、只看異常），
     * 這樣「列印」按下去印的就是畫面上篩出來的那些設備。
     */
    private function applyFilters($query, Request $request): void
    {
        $query
            ->when($request->filled('keyword'), function ($query) use ($request) {
                $keyword = $request->string('keyword');
                // 設備編號、資產編號、品牌、型號任一個包含關鍵字就算符合；括號包起來避免「或」影響其他篩選。
                $query->where(function ($q) use ($keyword) {
                    $q->where('device_code', 'like', "%{$keyword}%")
                      ->orWhere('asset_code', 'like', "%{$keyword}%")
                      ->orWhere('brand', 'like', "%{$keyword}%")
                      ->orWhere('model', 'like', "%{$keyword}%");
                });
            })
            ->when($request->filled('classroom_id'), fn ($query) => $query->where('classroom_id', $request->integer('classroom_id')))
            ->when($request->filled('device_category_id'), fn ($query) => $query->where('device_category_id', $request->integer('device_category_id')))
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->string('status')))
            // ?abnormal=1 只列出異常設備（維修中、已淘汰、停用）；教室主檔的「異常設備」數字會連到這裡。
            ->when($request->boolean('abnormal'), fn ($query) => $query->abnormal())
            // ?hide_disabled=1 不列已停用的設備：教室主檔的設備數字不算停用的，連過來的筆數才會一樣。
            ->when($request->boolean('hide_disabled'), fn ($query) => $query->whereNull('deleted_at'))
            // ?in_use=1 只列使用中的設備（不含已停用、已淘汰）；主控台「設備數量」卡片連到這裡，筆數才會和卡片一樣。
            ->when($request->boolean('in_use'), fn ($query) => $query->whereNull('deleted_at')->where('status', '!=', 'retired'));
    }

    /** 顯示新增設備表單（GET /devices/create）。 */
    public function create()
    {
        $categories = DeviceCategory::orderBy('name')->get();
        // 新增設備只能指到啟用中的教室，停用教室不該再被分配新設備
        $classrooms = Classroom::where('is_active', true)->orderBy('classroom_code')->get();

        return view('devices.create', compact('categories', 'classrooms'));
    }

    /** 接收新增表單（POST /devices）。 */
    public function store(Request $request)
    {
        $data = $this->validated($request);
        // 核取方塊沒勾的時候瀏覽器根本不會送這個欄位，所以用 boolean() 明確轉成 true / false。
        $data['is_core'] = $request->boolean('is_core');

        $device = Device::create($data);

        AuditLogger::log('created', $device, $data);
        // 新設備可能一開始就是異常狀態，所以要重新計算它所在教室的「設備異常」標記。
        DeviceStatusService::syncClassroom($device->classroom);
        $this->softDeleteIfDisabled($device);

        return redirect()->route('devices.index')->with('success', __('devices.flash.created'));
    }

    /** 檢視單一設備（GET /devices/{device}）；Device $device 由網址上的編號自動帶入。 */
    public function show(Device $device)
    {
        // load：補查關聯資料（類別、教室，以及教室所屬的部門）。
        $device->load(['category', 'classroom.department']);

        return view('devices.show', compact('device'));
    }

    /** 顯示編輯表單（GET /devices/{device}/edit）。 */
    public function edit(Device $device)
    {
        // 已淘汰是定案：設備資料整筆唯讀，不能編輯（只能查看）。
        if ($device->status === 'retired') {
            return redirect()->route('devices.show', $device)->with('error', '這台設備已淘汰，資料已定案，不能編輯。');
        }

        $categories = DeviceCategory::orderBy('name')->get();
        // 編輯時仍要能看到設備目前所在的教室，就算那間教室後來被停用了，
        // 否則下拉選單選不到目前值，表單一儲存就會把設備搬到別間教室
        $classrooms = Classroom::where('is_active', true)
            ->orWhere('id', $device->classroom_id)
            ->orderBy('classroom_code')
            ->get();

        // 選「已淘汰」時要先確認：告訴使用者這台設備名下有多少進行中的東西會一併中止。
        $retireImpact = [
            'repairs' => $device->repairRequests()->whereIn('status', RepairRequestStatus::openValues())->count(),
            'orders' => MaintenanceOrder::query()->where('device_id', $device->id)->unfinished()->count(),
            'plans' => MaintenancePlan::query()->where('device_id', $device->id)->where('is_active', true)->count(),
        ];

        return view('devices.edit', compact('device', 'categories', 'classrooms', 'retireImpact'));
    }

    /** 接收編輯表單（PUT /devices/{device}）。 */
    public function update(Request $request, Device $device)
    {
        if ($device->status === 'retired') {
            return redirect()->route('devices.show', $device)->with('error', '這台設備已淘汰，資料已定案，不能編輯。');
        }

        $data = $this->validated($request, $device->id);
        // 先把「狀態」與「核心設備」從一般資料拿出來，因為它們要走專用的服務寫入（見下面）。
        $newStatus = $data['status'];
        $newIsCore = $request->boolean('is_core');
        unset($data['status'], $data['is_core']);

        // 編輯頁可能是舊的（開著頁面的期間，設備因報修、驗收而改了狀態）。
        // 使用者沒改狀態（和開頁時一樣）→ 沿用資料庫現在的值，不蓋回去；使用者有改但狀態也已經變了 → 請他重新開啟再改。
        $original = $request->input('original_status');
        if (is_string($original) && $original !== '') {
            if ($newStatus === $original) {
                $newStatus = $device->status;
            } elseif ($device->status !== $original) {
                return back()->withInput()->withErrors(['status' => '這台設備的狀態剛剛已經變成「' . Device::statusLabel($device->status) . '」，請重新開啟編輯頁再修改。']);
            }
        }
        if ($request->has('original_is_core') && $newIsCore === $request->boolean('original_is_core')) {
            $newIsCore = $device->is_core;
        }

        // 還有沒結案的報修單時，不能把狀態從「維修中／已淘汰／停用」直接改回「正常」（要先把報修單處理完）。
        if ($newStatus === 'normal' && $device->status !== 'normal'
            && $device->repairRequests()->whereIn('status', RepairRequestStatus::openValues())->exists()) {
            return back()->withInput()->withErrors(['status' => '這台設備還有沒結案的報修單，不能直接改成「正常」。請先完成報修單的驗收。']);
        }

        // 記住修改前的教室：如果這次把設備搬到別間，舊教室也要重新計算異常標記。
        $oldClassroom = $device->classroom;

        $device->update($data);   // 先更新一般欄位（編號、品牌、教室...）
        AuditLogger::log('updated', $device, $data);

        // 狀態與核心旗標一律透過統一服務寫入，才會觸發 audit log 與教室異常旗標同步
        DeviceStatusService::updateStatus($device, $newStatus);
        DeviceStatusService::setCore($device, $newIsCore);

        // 設備換了教室：舊教室少了一台設備，要重新檢查它是不是還有異常設備；
        // 新教室多了一台設備（可能是壞掉的核心設備），也要重新檢查，不然新教室不會被標成異常。
        if ($oldClassroom && $oldClassroom->id !== $device->classroom_id) {
            DeviceStatusService::syncClassroom($oldClassroom);
            DeviceStatusService::syncClassroom(Classroom::find($device->classroom_id));
        }
        $this->softDeleteIfDisabled($device);

        return redirect()->route('devices.index')->with('success', __('devices.flash.updated'));
    }

    /** 在表單把狀態選成「停用」，和按「停用」按鈕一樣要軟刪除，列表上才有「還原」按鈕、也不能再報修。 */
    private function softDeleteIfDisabled(Device $device): void
    {
        if ($device->status !== 'disabled' || $device->trashed()) {
            return;
        }

        $classroom = $device->classroom()->first();
        $device->delete();
        DeviceStatusService::syncClassroom($classroom);
    }

    /** 停用設備（PATCH /devices/{device}/disable）：狀態改成 disabled 並軟刪除（資料保留，列表上仍看得到，可以還原）。 */
    public function disable(Device $device)
    {
        // 已淘汰是定案：不能再停用（資料唯讀，狀態也不能改成停用）。
        if ($device->status === 'retired') {
            return $this->backToList('devices.index')->with('error', '這台設備已淘汰，資料已定案，不能停用。');
        }

        DeviceStatusService::updateStatus($device, 'disabled', '設備停用');
        $classroom = $device->classroom;   // 先記住教室，因為刪除後還要用它重新計算異常標記
        $device->delete();
        DeviceStatusService::syncClassroom($classroom);

        // 停用核心設備會讓教室暫停預約，當下就講清楚，並告訴使用者怎麼恢復。
        $message = $device->is_core && $classroom
            ? __('devices.flash.disabled_core', ['classroom' => $classroom->name])
            : __('devices.flash.disabled');

        return $this->backToList('devices.index')->with('success', $message);
    }

    /**
     * 還原已停用的設備（PATCH /devices/{device}/restore）：取消軟刪除，狀態回到正常
     * （如果它還有「處理中」的報修就回到維修中），所在教室的異常標記一併重新計算。
     * 已停用的設備直接列在設備主檔，列上有「還原」按鈕。
     */
    public function restore(Device $device): \Illuminate\Http\RedirectResponse
    {
        if (! $device->trashed()) {
            return $this->backToList('devices.index')->with('error', __('devices.flash.not_disabled'));
        }

        $device->restore();
        // 待驗收的案件也還沒結束（驗收通過才恢復正常），一樣回到維修中。
        $status = $device->repairRequests()->whereIn('status', [RepairRequestStatus::InProgress->value, RepairRequestStatus::PendingReview->value])->exists() ? 'repairing' : 'normal';
        DeviceStatusService::updateStatus($device, $status, '設備還原（取消停用）');
        DeviceStatusService::syncClassroom($device->classroom);

        return $this->backToList('devices.index')->with('success', __('devices.flash.restored'));
    }

    /**
     * 匯出設備清單（GET /devices/export）：依目前的篩選條件輸出 Excel，單次最多 5000 筆，並寫入操作紀錄。
     * 預覽視窗會帶 columns[]（勾選的欄位）與 ids[]（勾選的設備）；流程見 ExportsList。
     */
    public function export(Request $request)
    {
        return $this->exportList($request, $this->exportQuery($request), DeviceExportColumns::class, '設備清單', '設備清單-', '設備', 5000);
    }

    /**
     * 匯出與預覽共用的查詢：和列表一樣的篩選條件（已停用的設備也包含），依設備編號排序。
     *
     * @return Builder<Device>
     */
    private function exportQuery(Request $request): Builder
    {
        $query = Device::withTrashed()->with(['category', 'classroom'])->orderBy('device_code');
        $this->applyFilters($query, $request);

        return $query;
    }

    /**
     * QR 貼紙批次列印（GET /devices/qr-sheet）：依目前的篩選條件，一次輸出可直接列印的 A4 貼紙頁。
     * 每張貼紙有 QR Code（指向設備固定入口網址）、設備編號、類別與品牌型號、所在教室。
     * 一次最多印 QR_SHEET_LIMIT 張，超過會提示「請加上篩選條件分批印」。
     */
    public function qrSheet(Request $request)
    {
        $query = Device::with(['category', 'classroom'])->orderBy('device_code');
        $this->applyFilters($query, $request);
        // 從「列印 QR 貼紙」預覽視窗勾選的設備（ids[]）：只印勾選的；沒帶就印目前篩選條件下的全部（最多 QR_SHEET_LIMIT 張）。
        $request->validate(['ids' => ['nullable', 'array'], 'ids.*' => ['integer']]);
        if ($request->filled('ids')) {
            $query->whereIn('devices.id', $request->input('ids'));
        }

        // 已淘汰的設備不再使用，不印 QR 貼紙（記下排除了幾台，畫面上會說明）。
        $excludedRetired = (clone $query)->where('status', 'retired')->count();
        $query->where('status', '!=', 'retired');

        $total = (clone $query)->count();
        $labels = $query->limit(self::QR_SHEET_LIMIT)->get()->map(fn (Device $device) => [
            'device' => $device,
            // 內嵌 SVG：不用另外載入圖片，列印時一次到位。
            'svg' => (string) QrCode::format('svg')->size(220)->margin(0)->generate(route('devices.entry', $device)),
        ]);

        AuditLogger::log('downloaded', null, ['type' => 'device_qr_sheet', 'count' => $labels->count()], '列印設備 QR 貼紙 ' . $labels->count() . ' 張');

        return view('devices.qr-sheet', ['labels' => $labels, 'total' => $total, 'limit' => self::QR_SHEET_LIMIT, 'excludedRetired' => $excludedRetired]);
    }

    /**
     * QR Code 只編碼設備識別碼指向的固定入口網址（devices.entry），
     * 不寫死教室/類別等會變動的資料，掃碼當下即時查詢最新狀態。
     */
    public function qrcode(Device $device)
    {
        // 這個設備的固定入口網址，例如 http://網站/d/DEV-001。
        $url = route('devices.entry', $device);

        // 產生 300px 的 SVG（向量圖，放大列印也不會模糊）並以圖片格式回傳給瀏覽器。
        return response(QrCode::format('svg')->size(300)->generate($url))
            ->header('Content-Type', 'image/svg+xml');
    }

    /**
     * 新增／編輯共用的驗證規則（想改欄位限制就改這裡）。
     * $ignoreId：編輯時傳入自己的編號，讓「設備編號不可重複」的檢查排除自己。
     */
    private function validated(Request $request, ?int $ignoreId = null): array
    {
        return $request->validate([
            // 設備編號：必填、不可重複（QR Code 網址用它，所以一定要唯一）。
            // 編號會放進網址（QR Code、設備履歷），含 / \ ? # % 會讓頁面打不開。
            'device_code' => ['required', 'string', 'max:255', 'not_regex:~[/\\\\?#%]~', 'unique:devices,device_code' . ($ignoreId ? ",{$ignoreId}" : '')],
            'asset_code' => ['nullable', 'string', 'max:255'],                        // 資產編號（學校財產編號），可不填
            'device_category_id' => ['required', 'exists:device_categories,id'],      // 設備類別：必須是真的存在的類別
            'brand' => ['nullable', 'string', 'max:255'],                             // 品牌
            'model' => ['nullable', 'string', 'max:255'],                             // 型號
            'serial_number' => ['nullable', 'string', 'max:255'],                     // 序號
            'warranty_end_date' => ['nullable', 'date', 'after_or_equal:2000-01-01', 'before:2100-01-01'],   // 保固到期日（合理範圍）
            // 教室不能指到已被軟刪除的教室，exists 預設不看 deleted_at
            'classroom_id' => ['required', Rule::exists('classrooms', 'id')->whereNull('deleted_at')],
            // 狀態只能是 Device::STATUSES 列出的幾種（normal / repairing / retired / disabled）。
            'status' => ['required', 'in:' . implode(',', Device::STATUSES)],
            'is_core' => ['sometimes', 'boolean'],                                    // 是否為核心設備；sometimes = 有送才檢查
        ], [
            // 已停用（軟刪除）的設備編號仍被占用，要讓人知道原因。
            'device_code.unique' => '這個設備編號已經被使用（可能是已停用的設備，停用的設備編號不能重複使用）。',
            'device_code.not_regex' => '設備編號不能包含 / \\ ? # % 這些符號（會讓 QR Code 與設備頁面打不開）。',
        ]);
    }
}
