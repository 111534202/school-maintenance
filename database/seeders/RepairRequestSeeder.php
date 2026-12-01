<?php

namespace Database\Seeders;

use App\Actions\CreateRepairRequestFromMaintenanceNg;
use App\Models\Classroom;
use App\Models\Device;
use App\Models\RepairRequest;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * 塞幾筆報修單測試資料，涵蓋 4 種常見情境（依《第四週個人工作計畫》第 6 項
 * 「Demo 情境資料」），並補上不同案件狀態，方便展示看板篩選、驗收流程、
 * 維修紀錄等各種畫面，不用臨時現場輸入：
 * 1. 一般故障（不影響上課）——狀態：新報修
 * 2. 核心設備故障（會影響上課）——狀態：處理中（設備維修中，教室暫停預約）
 * 3. 需要更換備品——狀態：處理中（等劉家芸的 InventoryService 接上後才能真的示範扣庫存）
 * 4. 保養檢查 NG 自動轉報修——透過 CreateRepairRequestFromMaintenanceNg 這個
 *    Action 建立，示範王佑恩的保養模組以後會怎麼呼叫
 * 5. 已派工，尚未開始處理——示範「重新指派」與「維修人員篩選」畫面
 * 6. 待驗收——已經填過一筆維修紀錄，示範「驗收通過/退回」畫面
 * 7. 已結案（且曾經被退回過一次）——示範完整跑過一輪的案件長什麼樣子
 */
class RepairRequestSeeder extends Seeder
{
    // 執行這個 Seeder：建立各種狀態的示範報修單與維修紀錄。
    public function run(): void
    {
        // 情境 1：一般故障，不影響上課。
        // 前四種情境的報修單清單（每筆是一張報修單的欄位資料）。
        // 報修人與維修人員：用真實的用戶帳號（UserDemoSeeder 已建立），這樣才符合報修單的歸屬規則——
        // 只有被指派的維修人員能處理、只有報修人能驗收（見 RepairRequestPolicy）。
        // 這些示範案件的報修人都設成示範教師帳號（帳號名稱 teacher）。
        $teacherId = User::where('account', 'teacher')->value('id');
        $userId = fn (string $name) => User::where('name', $name)->value('id');
        // 把部分示範報修單綁定到 DeviceSeeder 建立的真實設備（device_id），教室主檔、設備主檔與報修看板的連動才看得到數字：
        //   電機實習教室投影機 → DEV-0004（EE-201 的核心投影機，維修中，所以 EE-201 會被標成設備異常）；
        //   資訊教室二螢幕 → DEV-0003（IT-401，已派工、還沒開始處理，所以仍是正常）；
        //   創客教室印表機 → DEV-0006（IN-101，待驗收中所以仍是維修中）。
        // 示範報修單標題裡的教室要和發現地點一致，看板上才不會自相矛盾。
        $deviceId = fn (string $code) => Device::where('device_code', $code)->value('id');
        // 設備地點只能是現有教室（ClassroomSeeder 建立的 IT-301、IT-401、EE-201、IN-101）。
        $classroomId = fn (string $code) => Classroom::where('classroom_code', $code)->value('id');

        $requests = [
            [
                'title' => '資訊教室一其中一台電腦無法連網',
                'description' => "第 3 號機網路孔已換過仍無法連上網路，其他電腦正常。",
                'impact_level' => 'medium',
                'is_class_affected' => false,
                'status' => 'pending',
                'device_note' => '資訊教室一 3 號機',
                'classroom_id' => $classroomId('IT-301'),
                'requester_id' => $teacherId,
            ],
            // 情境 2：核心設備故障，正在影響上課。
            [
                'title' => '電機實習教室投影機完全無法開機',
                'description' => "已依知識庫步驟檢查電源線與插座，仍無反應，指示燈不亮。\n上課中無法投影，需要盡快處理。",
                'impact_level' => 'high',
                'is_class_affected' => true,
                'status' => 'in_progress',
                'assigned_to' => $userId('陳大成'),
                'device_note' => '電機實習教室投影機（核心設備）',
                'classroom_id' => $classroomId('EE-201'),
                'device_id' => $deviceId('DEV-0004'),
                'requester_id' => $teacherId,
            ],
            // 情境 3：需要更換備品。備品選擇串接要等劉家芸的 InventoryService
            // 確定介面後才能真正扣庫存（見 docs/待確認/Week3_劉家芸.md），
            // 這裡先示範「維修人員填單時發現需要換零件」的案件長什麼樣子。
            [
                'title' => '資訊教室一無線 AP 訊號微弱',
                'description' => "現場檢查疑似天線老化，可能需要更換無線 AP 的天線或整台更換。",
                'impact_level' => 'medium',
                'is_class_affected' => false,
                'status' => 'in_progress',
                'device_note' => '資訊教室一無線 AP',
                'classroom_id' => $classroomId('IT-301'),
                'requester_id' => $teacherId,
                'assigned_to' => $userId('陳大成'),
            ],
            // 情境 5：已派工但還沒開始處理，示範「重新指派」跟依維修人員篩選看板。
            [
                'title' => '資訊教室二螢幕不顯示筆電畫面',
                'description' => "接上 HDMI 線後投影幕沒有反應，筆電本身螢幕正常。",
                'impact_level' => 'low',
                'is_class_affected' => false,
                'status' => 'assigned',
                'device_note' => '資訊教室二螢幕',
                'classroom_id' => $classroomId('IT-401'),
                'device_id' => $deviceId('DEV-0003'),
                'requester_id' => $teacherId,
                'assigned_to' => $userId('王小明'),
                'scheduled_at' => now()->addDay(),
            ],
        ];

        // 逐一建立或更新。
        foreach ($requests as $request) {
            // 用標題找：已存在就更新，不存在就新增，重跑 Seeder 不會重複。
            RepairRequest::updateOrCreate(['title' => $request['title']], $request);
        }

        // 情境 4：保養檢查 NG，自動轉成報修單（不是直接塞資料，而是真的呼叫
        // CreateRepairRequestFromMaintenanceNg，這樣可以順便驗證這個 Action 本身沒問題）。
        // 還沒有這張保養轉入的報修單才建立（避免重複）。
        if (! RepairRequest::where('title', '投影機保養檢查 NG：燈泡亮度不足')->exists()) {
            // app(類別)：請 Laravel 建立這個 Action 物件，然後呼叫 execute()。
            app(CreateRepairRequestFromMaintenanceNg::class)->execute(
                sourceLabel: '定期保養檢查',
                title: '投影機保養檢查 NG：燈泡亮度不足',
                description: '定期保養檢查時發現燈泡亮度低於標準值，建議更換。',
                deviceNote: '資訊教室二投影機',
                impactLevel: 'medium',
            )->update(['classroom_id' => $classroomId('IT-401')]);
        }

        // 情境 6：待驗收——已經有一筆維修紀錄，示範「驗收通過/驗收退回」畫面。
        // 建立「待驗收」的報修單（並保留成變數，下面要替它補維修紀錄）。
        $pendingReview = RepairRequest::updateOrCreate(
            ['title' => '創客教室印表機卡紙'],
            [
                'description' => "印表機列印到一半就卡紙，取出卡住的紙後仍持續發生。",
                'impact_level' => 'low',
                'is_class_affected' => false,
                'status' => 'pending_review',
                'device_note' => '創客教室印表機',
                'classroom_id' => $classroomId('IN-101'),
                'device_id' => $deviceId('DEV-0006'),
                'requester_id' => $teacherId,
                'assigned_to' => $userId('劉小華'),
            ]
        );
        // 示範的維修紀錄開始時間在「現在之前」，所以報修單也要是更早送出的（維修開始時間不能早於報修送出）。
        $this->backdate($pendingReview, now()->subDay());
        // 還沒有維修紀錄才新增（doesntExist = 不存在），避免重跑時重複。
        if ($pendingReview->repairLogs()->doesntExist()) {
            $pendingReview->repairLogs()->create([
                'cause' => '滾輪老化，進紙時容易偏移導致卡紙。',
                'resolution' => '清潔滾輪並重新校正進紙路徑，測試連續列印 10 張正常。',
                'started_at' => now()->subHours(3),
                'ended_at' => now()->subHours(2),
                'total_hours' => 1.0,
            ]);
        }

        // 情境 7：已結案，且中間曾經被驗收退回過一次，示範完整跑過一輪流程的樣子
        // （repair_logs 會有兩筆：第一次沒修好被退回、第二次修好驗收通過）。
        // 建立「已結案」的報修單（保留成變數，下面要補兩筆維修紀錄）。
        $completed = RepairRequest::updateOrCreate(
            ['title' => '資訊教室二電燈忽明忽暗'],
            [
                'description' => "日光燈管閃爍不穩定，懷疑是老化或安定器問題。",
                'impact_level' => 'medium',
                'is_class_affected' => false,
                'status' => 'completed',
                'device_note' => '資訊教室二日光燈',
                'classroom_id' => $classroomId('IT-401'),
                'requester_id' => $teacherId,
                'assigned_to' => $userId('陳大成'),
            ]
        );
        $this->backdate($completed, now()->subDays(4));
        // 還沒有維修紀錄才新增，避免重複。
        if ($completed->repairLogs()->doesntExist()) {
            $completed->repairLogs()->create([
                // 第一次維修：以為只是接觸不良（之後驗收被退回，所以才有第二筆）。
                'cause' => '燈管兩端接觸不良。',
                'resolution' => '重新固定燈管兩端接點。',
                'started_at' => now()->subDays(2)->subHours(2),
                'ended_at' => now()->subDays(2)->subHours(1),
                'total_hours' => 1.0,
            ]);
            $completed->repairLogs()->create([
                // 第二次維修：找到真正原因並更換零件，驗收通過後結案。
                'cause' => '重新檢查後發現是安定器老化，非單純接觸不良。',
                'resolution' => '更換整組安定器，測試連續使用 30 分鐘無閃爍。',
                'parts_used_note' => '日光燈安定器 x1',
                'started_at' => now()->subDay()->subHours(2),
                'ended_at' => now()->subDay()->subHours(1),
                'total_hours' => 1.0,
            ]);
        }
    }

    /** 剛建立的示範報修單把送出時間往前挪（已經存在的資料不動，重跑 Seeder 不會改到真實資料）。 */
    private function backdate(RepairRequest $repairRequest, \Illuminate\Support\Carbon $at): void
    {
        if ($repairRequest->wasRecentlyCreated) {
            $repairRequest->created_at = $at;
            $repairRequest->saveQuietly();
        }
    }
}
