<?php

/*
 * 網站的「網址地圖」：哪個網址 → 交給哪個 Controller 的哪個方法。
 *
 * 【怎麼讀這個檔案】
 * - Route::get('/網址', ...)    ：瀏覽器「開啟」某個網址（讀取畫面）。
 * - Route::post(...)            ：瀏覽器「送出表單」（新增資料、登入...）。
 * - Route::patch / put / delete ：局部修改 / 整筆修改 / 刪除（表單會用隱藏欄位偽裝成這些動作）。
 * - Route::resource('名稱', Controller::class)：一次建立 7 個標準網址
 *     index 列表、create 新增表單、store 儲存新增、show 檢視、edit 編輯表單、update 儲存修改、destroy 刪除。
 *     ->except([...]) 排除不要的、->only([...]) 只要指定的。
 * - ->name('xxx.yyy')           ：幫這個網址取名字，之後程式與畫面用 route('xxx.yyy') 產生網址，
 *                                  這樣網址改了只要改這裡，不用到處找。
 * - ->middleware('can:權限代碼') ：這個網址要有該權限才進得去，沒有權限回 403（權限由「身分主檔」勾選決定）。
 * - Route::middleware(...)->group(function () { ... })：這一包網址共用同一個關卡。
 *
 * 【想新增一個功能頁面】1. 建 Controller；2. 在下面加一行路由並加上適當的 can:；
 * 3. 若是新的權限，先到 app/Support/PermissionCatalog.php 加上權限代碼。
 */

use App\Http\Controllers\AiSettingController;
use App\Http\Controllers\AttachmentController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\PasswordRecoveryController;
use App\Http\Controllers\ClassroomController;
use App\Http\Controllers\ClassroomReservationController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DepartmentController;
use App\Http\Controllers\DeviceCategoryController;
use App\Http\Controllers\DeviceController;
use App\Http\Controllers\DeviceEntryController;
use App\Http\Controllers\DeviceProfileController;
use App\Http\Controllers\KnowledgeBaseController;
use App\Http\Controllers\MajorController;
use App\Http\Controllers\MaintenanceCompletionRateController;
use App\Http\Controllers\MaintenanceItemController;
use App\Http\Controllers\MaintenanceOrderController;
use App\Http\Controllers\MaintenancePlanController;
use App\Http\Controllers\MaintenanceResultController;
use App\Http\Controllers\PreventiveCandidateController;
use App\Http\Controllers\PartController;
use App\Http\Controllers\PartPurchaseController;
use App\Http\Controllers\PartScrapController;
use App\Http\Controllers\RepairLogController;
use App\Http\Controllers\RepairRequestController;
use App\Http\Controllers\RepairCostAnalysisController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

// 首頁：已登入就到主控台，沒登入就到登入頁（原本是 Laravel 預設的歡迎頁，分享網址給別人時會先看到它）。
Route::get('/', function () {
    return redirect()->route(auth()->check() ? 'dashboard' : 'login');
});

// i18n 語言切換：把選的語言存進 session，然後導回原本那一頁。
// 只接受 SetLocale 中介層支援的代碼，其他一律忽略，避免任意字串污染 session。
// 放在 auth 群組外面，這樣未登入的登入頁也能切換語言。
Route::get('locale/{locale}', function (string $locale) {
    // {locale} 是網址上的變數，例如 /locale/en 時 $locale 就是 'en'。
    // 語言切換目前關閉（維持中文介面，config('app.locale_switcher')）：直接打網址也不會切成英文。
    if (config('app.locale_switcher') && in_array($locale, ['zh_TW', 'en'], true)) {
        session(['locale' => $locale]);   // 存進 session，之後每個請求都會套用
    }

    return back();   // 回到使用者原本在的那一頁
})->name('locale.switch');

// 舊網址相容：報修路由曾經叫 /repair-requests，後來改成 /repairs（對齊導覽選單的命名）。
// 瀏覽器書籤、歷史紀錄裡的舊網址自動轉址過去，不要讓使用者看到 404。
// {path?} 的問號代表「這段可有可無」，where('path', '.*') 讓它可以包含斜線（例如 /repair-requests/5/edit）。
// 301 代表「永久搬家」，瀏覽器與搜尋引擎之後會直接記住新網址。
Route::get('repair-requests/{path?}', function (?string $path = null) {
    return redirect('/repairs' . ($path ? '/' . $path : ''), 301);
})->where('path', '.*');

// 登入、登出：不需要登入就能進（否則沒人進得去登入頁）。
Route::get('/login', [LoginController::class, 'showLoginForm'])->name('login');   // 顯示登入表單
Route::post('/login', [LoginController::class, 'login']);                          // 送出帳號密碼
// 忘記密碼：用註冊帳號時的 Email 收臨時密碼（同一個 IP 一分鐘最多 5 次），登入後再設定新密碼。
Route::get('/forgot-password', [PasswordRecoveryController::class, 'showRequestForm'])->name('password.request');
Route::post('/forgot-password', [PasswordRecoveryController::class, 'sendTemporaryPassword'])->middleware('throttle:5,1')->name('password.email');
Route::post('/logout', [LoginController::class, 'logout'])->name('logout');        // 登出

// ---- 免登入查詢課表 ----
// 登入頁的「查詢課表（免登入）」：和空間預約同一個頁面（reservations.create），只是不顯示「我的申請」、
// 不能選時段送出（點了會跳出「若需預約請先登入」）。已登入的人直接導到空間預約。
// 課表資料只有課程與「已預約／待審核」狀態，不帶出是哪一班預約的。
Route::middleware('throttle:60,1')->group(function () {
    Route::get('/schedule', [ClassroomReservationController::class, 'browse'])->name('schedule');
    Route::get('/schedule/timetable/week', [\App\Http\Controllers\TimetableController::class, 'publicWeek'])
        ->name('schedule.timetable.week');
    // 從查詢課表頁按「登入」：登入後直接回到空間預約（登入頁網址帶 next=reservation，只有這個入口會帶）。
    // 沒登入就直接開空間預約頁、被擋下後再登入的人，登入後仍然回主控台。
    Route::get('/schedule/login', function () {
        return redirect()->route('login', ['next' => \App\Http\Controllers\Auth\LoginController::NEXT_RESERVATION]);
    })->name('schedule.login');
});

// 權限一律用 `can:權限代碼` 保護（權限清單見 App\Support\PermissionCatalog，
// 每個身分有哪些權限由「身分主檔」勾選決定；系統管理員永遠全開）。
// 下面整個群組套用 'auth'：一定要先登入，沒登入會被導到登入頁；
// 再套用 'active'：帳號被停用的人（包含靠「記住我」cookie 自動登入的）會被強制登出。
Route::middleware(['auth', 'active', 'password.fresh'])->group(function () {
    // 右下角「AI 客服」：所有登入者都能問，回答依各自的權限與資料範圍；限制每分鐘 20 次避免被狂送。
    Route::post('/assistant/ask', [\App\Http\Controllers\AssistantController::class, 'ask'])->middleware('throttle:20,1')->name('assistant.ask');

    // 設定新密碼：用臨時密碼登入後只能來這裡（password.fresh 中介層）；平常登入的人也能自己改。
    Route::get('/password/change', [PasswordRecoveryController::class, 'showChangeForm'])->name('password.change');
    Route::post('/password/change', [PasswordRecoveryController::class, 'change'])->middleware('throttle:10,1,password-change')->name('password.update');   // 限制猜目前密碼的次數

    // 主控台（登入後的首頁）：所有登入者都能看，卡片與圖表依權限顯示不同內容。
    Route::get('/dashboard', DashboardController::class)->name('dashboard');

    // 設備入口頁：QR / URL 掃描後看到的頁面，任何登入角色都能看，不限管理端
    // {device:device_code} 代表「網址上的值用 device_code 欄位去找設備」，所以網址是 /d/設備編號。
    Route::get('/d/{device:device_code}', [DeviceEntryController::class, 'show'])->name('devices.entry');

    // ---- 保養與 AI 預測性維護（王佑恩）----
    // 權限分四個（見 PermissionCatalog 的 maintenance 群組，由「身分主檔」勾選）：
    //   maintenance.view        查看保養項目／計畫／工單／結果、設備履歷、保養完成率
    //   maintenance.manage      新增、修改、停用保養項目與計畫，由計畫建立工單
    //   maintenance.report      回報保養結果（OK／NG，NG 會轉報修）
    //   ai-maintenance.manage   AI 預防保養：掃描、審核候選、調整參數
    // 預設值（待全組確認）：設備管理員四項全有、維修人員 view+report、主管 view、教師沒有；系統管理員永遠全開。
    // 注意：管理類路由（create / {id}/edit）要放在 view 之前註冊，網址才不會被當成 {id}。

    // 保養項目（maintenance_items）— 第 1 週任務 1
    Route::prefix('maintenance-items')->name('maintenance-items.')->group(function () {
        Route::middleware('can:maintenance.manage')->group(function () {
            Route::get('/create', [MaintenanceItemController::class, 'create'])->name('create');
            Route::post('/', [MaintenanceItemController::class, 'store'])->name('store');
            Route::get('/{maintenanceItem}/edit', [MaintenanceItemController::class, 'edit'])->name('edit');
            Route::put('/{maintenanceItem}', [MaintenanceItemController::class, 'update'])->name('update');
            Route::patch('/{maintenanceItem}/toggle-status', [MaintenanceItemController::class, 'toggleStatus'])->name('toggle-status');
        });
        Route::get('/', [MaintenanceItemController::class, 'index'])->middleware('can:maintenance.view')->name('index');
    });

    // 保養計畫（maintenance_plans）— 第 1 週任務 2、3
    Route::prefix('maintenance-plans')->name('maintenance-plans.')->group(function () {
        Route::middleware('can:maintenance.manage')->group(function () {
            Route::get('/create', [MaintenancePlanController::class, 'create'])->name('create');
            Route::post('/', [MaintenancePlanController::class, 'store'])->name('store');
            Route::get('/{maintenancePlan}/edit', [MaintenancePlanController::class, 'edit'])->name('edit');
            Route::put('/{maintenancePlan}', [MaintenancePlanController::class, 'update'])->name('update');
            Route::patch('/{maintenancePlan}/toggle-status', [MaintenancePlanController::class, 'toggleStatus'])->name('toggle-status');
            Route::post('/{maintenancePlan}/create-order', [MaintenanceOrderController::class, 'storeFromPlan'])->name('create-order');
        });
        Route::get('/', [MaintenancePlanController::class, 'index'])->middleware('can:maintenance.view')->name('index');
    });

    // 保養工單（maintenance_orders）— 第 1 週任務 4、5、6
    Route::prefix('maintenance-orders')->name('maintenance-orders.')->group(function () {
        // 保養結果（maintenance_results）— 第 2 週任務，OK/NG 回報與 NG 轉報修：需要 maintenance.report。
        Route::middleware('can:maintenance.report')->group(function () {
            Route::get('/{maintenanceOrder}/result/create', [MaintenanceResultController::class, 'create'])->name('results.create');
            Route::post('/{maintenanceOrder}/result', [MaintenanceResultController::class, 'store'])->name('results.store');
            Route::patch('/{maintenanceOrder}/start', [MaintenanceOrderController::class, 'start'])->name('start');   // 開始保養：待處理 → 進行中
        });

        // 修改排定日期與取消（刪除）保養工單：需要 maintenance.manage（取消與刪除是同一件事，軟刪除）。
        Route::middleware('can:maintenance.manage')->group(function () {
            Route::get('/{maintenanceOrder}/edit', [MaintenanceOrderController::class, 'edit'])->name('edit');
            Route::put('/{maintenanceOrder}', [MaintenanceOrderController::class, 'update'])->name('update');
            Route::patch('/{maintenanceOrder}/assign', [MaintenanceOrderController::class, 'assign'])->name('assign');   // 指派負責人
            Route::delete('/{maintenanceOrder}', [MaintenanceOrderController::class, 'destroy'])->name('destroy');
        });

        // 查看類：需要 maintenance.view。第 3 週任務 3：結果詳細頁獨立一頁，不只嵌在工單詳細頁裡。
        Route::middleware('can:maintenance.view')->group(function () {
            Route::get('/', [MaintenanceOrderController::class, 'index'])->name('index');
            Route::get('/export', [MaintenanceOrderController::class, 'export'])->name('export');   // 匯出 Excel（要在 /{maintenanceOrder} 之前）
            Route::get('/{maintenanceOrder}', [MaintenanceOrderController::class, 'show'])->name('show');
            Route::get('/{maintenanceOrder}/result', [MaintenanceResultController::class, 'show'])->name('results.show');
        });
    });

    // 設備履歷（device_profile）— 第 3 週任務 2：以設備為中心的唯讀彙總頁，
    // 不建立新資料表，報修/維修/附件直接讀彭仕衡的 RepairRequest / RepairLog / Attachment（報修單另依 visibleTo 過濾）。
    Route::prefix('device-profile')->name('device-profile.')->middleware('can:maintenance.view')->group(function () {
        Route::get('/', [DeviceProfileController::class, 'index'])->name('index');
        Route::get('/{device:device_code}', [DeviceProfileController::class, 'show'])->withTrashed()->name('show');   // 停用的設備仍可查履歷
    });

    // 保養完成率資料接口（第 3 週任務 4）— 給劉家芸的 Dashboard 模組呼叫，回傳 JSON，不是使用者頁面。
    Route::get('maintenance-completion-rate', [MaintenanceCompletionRateController::class, 'index'])
        ->middleware('can:maintenance.view')->name('maintenance-completion-rate.index');

    // 成本分析報表：唯讀頁面，裡面有零件單價與材料費，只限有「零件庫存」權限（parts.manage）的人。
    Route::get('repair-cost-analysis', [RepairCostAnalysisController::class, 'index'])
        ->middleware('can:parts.manage')
        ->name('repair-cost-analysis.index');

    Route::get('repair-cost-analysis/export/excel', [
        RepairCostAnalysisController::class,
        'exportExcel',
    ])
        ->middleware('can:parts.manage')
        ->name('repair-cost-analysis.export.excel');


    // AI 預防保養（第 4 週任務 2、3）：候選審核與參數設定，需要 ai-maintenance.manage（預設只有設備管理員，admin 永遠有）。
    Route::middleware('can:ai-maintenance.manage')->prefix('ai-maintenance')->group(function () {
        Route::get('candidates', [PreventiveCandidateController::class, 'index'])->name('preventive-candidates.index');
        Route::post('candidates/scan', [PreventiveCandidateController::class, 'scan'])->name('preventive-candidates.scan');
        Route::post('candidates/{preventiveCandidate}/approve', [PreventiveCandidateController::class, 'approve'])->name('preventive-candidates.approve');
        Route::post('candidates/{preventiveCandidate}/reject', [PreventiveCandidateController::class, 'reject'])->name('preventive-candidates.reject');

        Route::get('settings', [AiSettingController::class, 'edit'])->name('ai-settings.edit');
        Route::put('settings', [AiSettingController::class, 'update'])->name('ai-settings.update');
    });

    // ---- 主檔管理 ----
    // 教室主檔：沒有 show（檢視）與 destroy（刪除），教室只能停用不能刪。
    Route::middleware('can:classrooms.manage')->group(function () {
        Route::resource('classrooms', ClassroomController::class)->except(['show', 'destroy']);
        Route::patch('classrooms/{classroom}/toggle', [ClassroomController::class, 'toggle'])->name('classrooms.toggle');   // 啟用／停用
    });

    // ---- 空間預約 ----
    // 所有登入使用者都可以申請預約及查看自己的申請；
    // 預約管理者則可以查看所有人的申請。
    Route::prefix('reservations')->name('reservations.')->group(function () {
        Route::get('/', [ClassroomReservationController::class, 'index'])
            ->name('index');

        Route::get('/timetable', [\App\Http\Controllers\TimetableController::class, 'day'])
            ->name('timetable');
        Route::get('/timetable/week', [\App\Http\Controllers\TimetableController::class, 'week'])
            ->name('timetable.week');

        Route::get('/create', [ClassroomReservationController::class, 'create'])
            ->name('create');

        // 匯出 Excel：有審核權限的人匯出全部申請，其他人只匯出自己的。
        Route::get('/export', [ClassroomReservationController::class, 'export'])
            ->name('export');

        // 我的申請（有審核權限的人在空間申請右上角打開的對話框）
        Route::get('/mine', [ClassroomReservationController::class, 'mine'])
            ->name('mine');

        Route::post('/', [ClassroomReservationController::class, 'store'])
            ->name('store');

        // 逐節審核：每一節選同意或拒絕（申請人選了「整筆」的，只能全部同意或全部拒絕）
        Route::post('/{reservation}/review', [
            ClassroomReservationController::class,
            'review',
        ])->name('review');

        // 整筆同意（所有還沒審核的節次都同意）
        Route::post('/{reservation}/approve', [
            ClassroomReservationController::class,
            'approve',
        ])->name('approve');

        // 整筆拒絕
        Route::post('/{reservation}/reject', [
            ClassroomReservationController::class,
            'reject',
        ])->name('reject');

        // 預約詳細頁（放最後，避免 /timetable、/create 被當成預約編號）
        Route::get('/{reservation}', [ClassroomReservationController::class, 'show'])
            ->whereNumber('reservation')
            ->name('show');
    });

    // 設備類別主檔：沒有 show（類別沒有獨立檢視頁）。
    Route::middleware('can:device-categories.manage')->group(function () {
        Route::resource('device-categories', DeviceCategoryController::class)->except(['show']);
    });

    // 零件庫存：需要 parts.manage 權限（身分主檔勾選；設備管理員預設有）。
    // parts.show 是零件履歷；採購紀錄掛在零件底下（新增採購會增加庫存），權限相同。
    Route::middleware('can:parts.manage')->group(function () {
        // 即時檢查零件編號是否重複（要放在 resource 前面，否則 check-code 會被當成零件編號）。
        Route::get('parts/check-code', [PartController::class, 'checkCode'])->name('parts.check-code');
        Route::get('parts/low-stock/export', [PartController::class, 'exportLowStock'])->name('parts.low-stock.export');
        // 零件清單匯出 Excel：預覽視窗勾選的零件與欄位
        Route::get('parts/export/{format}', [PartController::class, 'export'])->whereIn('format', ['excel'])->name('parts.export');
        // 零件庫存列表點一筆：在畫面中的對話框顯示零件基本資料（再按「查看詳細」進零件履歷）
        Route::get('parts/{part}/summary', [PartController::class, 'summary'])->name('parts.summary');
        // 零件履歷匯出 Excel：預覽視窗勾選的區塊與欄位
        Route::get('parts/{part}/history-export/{format}', [PartController::class, 'exportHistory'])->whereIn('format', ['excel'])->name('parts.history.export');
        Route::resource('parts', PartController::class);
        // 採購紀錄與報廢紀錄送出後就定案（唯讀）：只能新增與查看，不能修改、刪除或取消。
        Route::resource('parts.purchases', PartPurchaseController::class)->only(['create', 'store', 'show']);
        Route::resource('parts.scraps', PartScrapController::class)->only(['create', 'store']);
    });

    // 設備主檔：沒有 destroy，改用 disable（停用 + 軟刪除）。
    Route::middleware('can:devices.manage')->group(function () {
        // QR 貼紙批次列印：要放在 resource 前面，否則 /devices/qr-sheet 會被當成某台設備的編號。
        Route::get('devices/export', [DeviceController::class, 'export'])->name('devices.export');   // 匯出 Excel（要在 resource 前面）
        Route::get('devices/qr-sheet', [DeviceController::class, 'qrSheet'])->name('devices.qr-sheet');
        Route::resource('devices', DeviceController::class)->except(['destroy']);
        Route::patch('devices/{device}/disable', [DeviceController::class, 'disable'])->name('devices.disable');   // 停用設備
        Route::patch('devices/{device}/restore', [DeviceController::class, 'restore'])->withTrashed()->name('devices.restore');   // 還原已停用的設備
        Route::get('devices/{device}/qrcode', [DeviceController::class, 'qrcode'])->name('devices.qrcode');        // 產生 QR Code 圖片
    });

    // 批次匯入（設備、用戶）：下載範本 → 上傳預覽 → 確認寫入。權限依種類在控制器內檢查（devices.manage／users.manage）。
    Route::prefix('import/{type}')->whereIn('type', ['devices', 'users'])->name('imports.')->group(function () {
        Route::get('/', [\App\Http\Controllers\BulkImportController::class, 'index'])->name('index');
        Route::get('/template', [\App\Http\Controllers\BulkImportController::class, 'template'])->name('template');
        Route::post('/preview', [\App\Http\Controllers\BulkImportController::class, 'preview'])->name('preview')->middleware('throttle:20,1');
        Route::post('/confirm', [\App\Http\Controllers\BulkImportController::class, 'confirm'])->name('confirm')->middleware('throttle:10,1');
        Route::post('/batches/{batch}/undo', [\App\Http\Controllers\BulkImportController::class, 'undo'])->name('undo')->middleware('throttle:10,1');   // 整批復原
    });

    // 寄信設定：需要 mail-settings.manage（預設只有系統管理員）。填寄信用的信箱帳號、寄測試信；密碼加密存放。
    Route::middleware('can:mail-settings.manage')->prefix('mail-settings')->name('mail-settings.')->group(function () {
        Route::get('/', [\App\Http\Controllers\MailSettingController::class, 'edit'])->name('edit');
        Route::put('/', [\App\Http\Controllers\MailSettingController::class, 'update'])->name('update');
        Route::post('/test', [\App\Http\Controllers\MailSettingController::class, 'test'])->name('test')->middleware('throttle:10,1');
    });

    // 資料備份：需要 backups.manage（預設只有系統管理員）。每月 1 號凌晨 0 點自動備份，也可手動備份、下載、還原。
    Route::middleware('can:backups.manage')->prefix('backups')->name('backups.')->group(function () {
        Route::get('/', [\App\Http\Controllers\BackupController::class, 'index'])->name('index');
        Route::post('/', [\App\Http\Controllers\BackupController::class, 'store'])->name('store');
        Route::post('/settings', [\App\Http\Controllers\BackupController::class, 'settings'])->name('settings');
        Route::get('/{name}/download', [\App\Http\Controllers\BackupController::class, 'download'])->name('download');
        Route::post('/{name}/restore', [\App\Http\Controllers\BackupController::class, 'restore'])->name('restore');
    });

    // 操作紀錄：只能查看，需要 audit-logs.view 權限。
    Route::get('audit-logs', [AuditLogController::class, 'index'])
        ->middleware('can:audit-logs.view')->name('audit-logs.index');
    Route::get('audit-logs/export', [AuditLogController::class, 'export'])
        ->middleware('can:audit-logs.view')->name('audit-logs.export');

    // 用戶主檔（帳號管理）：可以改任何人的身分與密碼，所以是獨立的權限。
    Route::middleware('can:users.manage')->group(function () {
        Route::get('users/export', [UserController::class, 'export'])->name('users.export');   // 匯出 Excel（要在 resource 前面）
        Route::resource('users', UserController::class)->except(['show']);
        Route::patch('users/{user}/toggle', [UserController::class, 'toggle'])->name('users.toggle');                          // 啟用／停用
        Route::post('users/{user}/reset-password', [UserController::class, 'resetPassword'])->name('users.reset-password');   // 重設密碼
        // withTrashed()：還原的對象是已被軟刪除的帳號，預設的路由綁定找不到它們。
        Route::patch('users/{user}/restore', [UserController::class, 'restore'])->withTrashed()->name('users.restore');
        // 永久刪除：對象同樣是已被軟刪除的帳號；這裡是真的從資料庫移除，不能還原。
        Route::delete('users/{user}/force', [UserController::class, 'forceDestroy'])->withTrashed()->name('users.force-destroy');
    });

    // 身分主檔：決定每個身分開放哪些權限（像 Discord 的身分組）。
    Route::middleware('can:roles.manage')->group(function () {
        Route::resource('roles', RoleController::class)->except(['show']);
    });

    // 部門主檔：用戶主檔、教室主檔的部門下拉選單都從這裡來。
    // 科系主檔：空間申請的「科系 → 年級 → 班級」下拉選單來源，需要 majors.manage 權限。
    Route::middleware('can:majors.manage')->group(function () {
        Route::resource('majors', MajorController::class)->except(['show']);
        Route::patch('majors/{major}/toggle', [MajorController::class, 'toggle'])->name('majors.toggle');   // 啟用／停用
    });

    Route::middleware('can:departments.manage')->group(function () {
        Route::resource('departments', DepartmentController::class)->except(['show']);
        Route::patch('departments/{department}/toggle', [DepartmentController::class, 'toggle'])->name('departments.toggle');   // 啟用／停用
    });

    // ---- feature/repair（彭仕衡）：自助知識庫 + 報修 + 維修主流程 ----
    // 路由名稱用 repairs（不是 repair-requests），對齊林政寬 nav-links 的
    // Route::has('repairs.index') 跟 DeviceEntryController 導去報修的連結命名。

    // 知識庫：所有登入者都能看，新增／修改／刪除需要 knowledge-base.manage。
    // 管理用的路由一定要先註冊，create 才不會被 {knowledge_base} 當成文章 id。
    Route::resource('knowledge-base', KnowledgeBaseController::class)
        ->only(['create', 'store', 'edit', 'update', 'destroy'])
        ->middleware('can:knowledge-base.manage');
    Route::resource('knowledge-base', KnowledgeBaseController::class)->only(['index', 'show']);

    // 「問題已解決」最小流程：只做跳轉並顯示感謝訊息，不記錄額外狀態。
    Route::get('knowledge-base/{knowledge_base}/resolved', [KnowledgeBaseController::class, 'resolved'])
        ->name('knowledge-base.resolved');

    // 提出報修需要 repairs.create。device-lookup 是新增報修頁「掃描設備條碼」用的 JSON 查詢，
    // 用 ?code= 查詢參數而不是網址片段，因為掃到的內容可能是整串網址（含斜線）。
    // 這兩條一定要放在下面 index/show 之前，不然 repairs/create 會被當成 repairs/{repair_request}。
    Route::middleware('can:repairs.create')->group(function () {
        Route::get('repairs/device-lookup', [RepairRequestController::class, 'deviceLookup'])
            ->name('repairs.device-lookup');
        Route::resource('repairs', RepairRequestController::class)
            ->parameters(['repairs' => 'repair_request'])
            ->only(['create', 'store']);
    });

    // 匯出 Excel（要放在 repairs/{repair_request} 之前）：和看板一樣只含這位用戶看得到的案件。
    Route::get('repairs/export', [RepairRequestController::class, 'export'])->name('repairs.export');

    // 看板與詳細頁：所有登入者都能看。
    // ->parameters(...) 讓 resource 路由的網址參數也叫 repair_request，跟下面
    // assign/start/reassign 等動作路由的參數名稱一致（預設縮寫成 {repair} 會讓隱性路由模型綁定對不上）。
    // ->withTrashed()：取消（軟刪除）後報修人原本的連結還是要打得開（唯讀的「已取消」畫面），
    // 不要變成 404；其他會改變狀態的動作路由（assign/start/destroy…）沒有加這個，維持原本排除軟刪除的行為。
    Route::resource('repairs', RepairRequestController::class)
        ->parameters(['repairs' => 'repair_request'])
        ->only(['index', 'show'])
        ->withTrashed();

    // 保養排日期時看設備所在教室的一週課表（權限在控制器內檢查：保養管理或 AI 預防保養管理）。
    Route::get('device-timetable/{device}', [\App\Http\Controllers\TimetableController::class, 'deviceWeek'])->name('devices.timetable');

    // 附件下載（報修與維修紀錄的照片、影片）：檔案存在私有磁碟，不能直接用網址開，
    // 這裡先檢查「能不能檢視所屬的報修單」才輸出檔案（見 AttachmentController）。
    Route::get('attachments/{attachment}', [AttachmentController::class, 'show'])->name('attachments.show');

    // 派工與重新指派（重新指派不改變案件狀態）：需要 repairs.dispatch。
    Route::middleware('can:repairs.dispatch')->group(function () {
        Route::post('repairs/{repair_request}/assign', [RepairRequestController::class, 'assign'])->name('repairs.assign');
        Route::post('repairs/{repair_request}/reassign', [RepairRequestController::class, 'reassign'])->name('repairs.reassign');
        // 修改與取消（刪除）報修單：同樣需要 repairs.dispatch（取消與刪除是同一件事，軟刪除）。
        Route::get('repairs/{repair_request}/edit', [RepairRequestController::class, 'edit'])->name('repairs.edit');
        Route::put('repairs/{repair_request}', [RepairRequestController::class, 'update'])->name('repairs.update');
        Route::delete('repairs/{repair_request}', [RepairRequestController::class, 'destroy'])->name('repairs.destroy');
        // 派工時查詢報修地點那間教室的一週課表，挑空堂當建議處理時間。
        Route::get('repairs/{repair_request}/timetable', [\App\Http\Controllers\TimetableController::class, 'repairWeek'])->name('repairs.timetable');
    });

    // 維修人員處理：開始處理、填維修紀錄（送出後自動推進到待驗收）：需要 repairs.process。
    Route::middleware('can:repairs.process')->group(function () {
        Route::post('repairs/{repair_request}/start', [RepairRequestController::class, 'start'])->name('repairs.start');
        Route::get('repairs/{repair_request}/repair-logs/create', [RepairLogController::class, 'create'])->name('repair-logs.create');
        Route::post('repairs/{repair_request}/repair-logs', [RepairLogController::class, 'store'])->name('repair-logs.store');
    });

    // 驗收通過結案 / 驗收不通過退回重修：需要 repairs.accept。
    Route::middleware('can:repairs.accept')->group(function () {
        Route::post('repairs/{repair_request}/complete', [RepairRequestController::class, 'complete'])->name('repairs.complete');
        Route::post('repairs/{repair_request}/reject', [RepairRequestController::class, 'reject'])->name('repairs.reject');
    });
});
