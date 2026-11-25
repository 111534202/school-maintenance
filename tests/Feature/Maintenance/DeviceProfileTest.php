<?php

namespace Tests\Feature\Maintenance;

use App\Models\Device;
use App\Models\MaintenanceOrder;
use App\Models\MaintenanceResult;
use App\Models\RepairLog;
use App\Models\RepairRequest;
use App\Services\AI\PreventiveCandidateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\CreatesMaintenanceFixtures;
use Tests\TestCase;

/**
 * 第 4 週任務 5、6：設備履歷頁（保養紀錄來源標籤、AI 風險評估）。
 * 第 5 週任務 3：設備履歷回歸（報修／維修紀錄／附件完整、不重複不遺漏、遵守報修單檢視權限）。
 */
class DeviceProfileTest extends TestCase
{
    use CreatesMaintenanceFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-10-07 09:00:00'));
        $this->actingAs($this->makeUser('technician'));
    }

    public function test_profile_shows_periodic_and_ai_source_labels(): void
    {
        $device = $this->makeDevice('T-PROF');
        $this->addHistory($device, 'ononnn');
        $this->makeOpenOrder($device, dueInDays: 1, source: MaintenanceOrder::SOURCE_AI);

        $this->get(route('device-profile.show', $device))
            ->assertOk()
            ->assertSee('T-PROF')
            ->assertSee('定期')
            ->assertSee('AI 辨識');
    }

    // 摘要的「已完成」要和列表上的標籤一致：NG 的工單列表顯示「待轉報修」，不能算成已完成。
    // feature 分支的流程：NG 的工單先是「已轉報修」，轉出的報修單都結案後才自動「已完成」（列表也顯示已完成），
    // 所以「已完成」只看工單狀態：還在已轉報修的不算，報修都結案、已完成的算。
    public function test_completed_count_follows_the_order_status(): void
    {
        $device = $this->makeDevice();
        $this->addHistory($device, 'onon');
        MaintenanceOrder::query()->whereHas('result', fn ($q) => $q->where('result', 'ng'))->oldest('id')->first()
            ->update(['status' => MaintenanceOrder::STATUS_CONVERTED]);

        $this->get(route('device-profile.show', $device))
            ->assertOk()
            ->assertSee('共 4 筆、已完成 3 筆', false);
    }

    public function test_profile_shows_the_ai_risk_breakdown(): void
    {
        $device = $this->makeDevice();
        $this->addHistory($device, 'ononnn');

        $this->get(route('device-profile.show', $device))
            ->assertOk()
            ->assertSee('AI 風險評估')
            ->assertSee('0.633')
            ->assertSee('結尾連續 NG 次數');
    }

    public function test_profile_explains_when_history_is_insufficient(): void
    {
        $device = $this->makeDevice();
        $this->addHistory($device, 'nn');

        $this->get(route('device-profile.show', $device))
            ->assertOk()
            ->assertSee('保養歷史不足');
    }

    public function test_profile_lists_candidates_for_the_device(): void
    {
        $device = $this->makeDevice();
        $this->addHistory($device, 'ononnn');
        app(PreventiveCandidateService::class)->scan();

        $this->get(route('device-profile.show', $device))
            ->assertOk()
            ->assertSee('待審核');
    }

    private function repairWithLog(Device $device, string $title, string $status, array $logs = [], array $attrs = []): RepairRequest
    {
        $repair = RepairRequest::factory()->create(array_merge([
            'title' => $title,
            'status' => $status,
            'device_id' => $device->id,
        ], $attrs));

        foreach ($logs as $log) {
            RepairLog::factory()->create(array_merge(['repair_request_id' => $repair->id], $log));
        }

        return $repair;
    }

    private function attach(RepairRequest|RepairLog $owner, string $name): void
    {
        $owner->attachments()->create([
            'file_path' => 'attachments/'.$name,
            'file_name' => $name,
            'mime_type' => 'image/jpeg',
            'size_bytes' => 1234,
        ]);
    }

    public function test_profile_lists_every_repair_log_and_attachment_for_two_devices_without_duplicates(): void
    {
        $this->actingAs($this->makeUser('admin'));
        $deviceA = $this->makeDevice('T-REP-A');
        $deviceB = $this->makeDevice('T-REP-B');

        $repairA = $this->repairWithLog($deviceA, '風扇異音報修', 'completed', [
            ['cause' => '風扇軸承磨損', 'resolution' => '更換風扇', 'parts_used_note' => '散熱風扇 x1', 'total_hours' => 2.00],
            ['cause' => '複查仍有雜音', 'resolution' => '重新鎖固', 'parts_used_note' => null, 'total_hours' => 1.50],
        ]);
        $this->attach($repairA, 'req-photo.jpg');
        $this->attach($repairA->repairLogs()->orderBy('id')->first(), 'log-photo.jpg');

        $repairB = $this->repairWithLog($deviceB, '電源無法開機報修', 'assigned', [
            ['cause' => '電源供應器故障', 'resolution' => '更換電源', 'total_hours' => 3.00],
        ]);
        $this->attach($repairB, 'b-photo.jpg');

        $htmlA = $this->get(route('device-profile.show', $deviceA))->assertOk()->getContent();
        $this->assertSame(1, substr_count($htmlA, '風扇異音報修'));
        // 維修紀錄用表格列出（每張報修單一列、工時是各筆維修紀錄加總）；完整內容按「詳細」在對話框看報修案件。
        $this->assertStringContainsString('<h2 class="tb-section-title">維修紀錄</h2>', $htmlA);
        $this->assertStringContainsString('3.50 小時', $htmlA);
        $this->assertStringContainsString('href="' . route('repairs.show', $repairA) . '" class="btn btn-sm btn-outline-primary" data-modal-frame', $htmlA);
        $this->assertStringContainsString('共 1 張報修單、工時累計 3.50 小時', $htmlA);
        // 同一張報修單的附件（報修照片＋維修紀錄照片）合成一列「報修單 #編號」，點了在預覽視窗看這張單的全部附件。
        $this->assertSame(1, substr_count($htmlA, '</i>報修單 #' . $repairA->id . '<span class="text-muted ms-2">2 個檔案</span></a>'));
        $this->assertStringContainsString('2 個檔案', $htmlA);
        $this->assertSame(1, substr_count($htmlA, 'req-photo.jpg&quot;'));
        $this->assertSame(1, substr_count($htmlA, 'log-photo.jpg&quot;'));
        $this->assertStringContainsString('附件（2）', $htmlA);
        $this->assertStringNotContainsString('電源無法開機報修', $htmlA);
        $this->assertStringNotContainsString('b-photo.jpg', $htmlA);

        $htmlB = $this->get(route('device-profile.show', $deviceB))->assertOk()->getContent();
        $this->assertSame(1, substr_count($htmlB, '電源無法開機報修'));
        $this->assertStringContainsString('工時累計 3.00 小時', $htmlB);
        $this->assertStringContainsString('附件（1）', $htmlB);
        $this->assertStringNotContainsString('風扇異音報修', $htmlB);
    }

    public function test_profile_only_shows_repair_requests_the_viewer_may_see(): void
    {
        $technician = $this->makeUser('technician');
        $other = $this->makeUser('technician');
        $this->actingAs($technician);
        $device = $this->makeDevice('T-REP-PRIV');

        $this->repairWithLog($device, '指派給我的案件', 'assigned', [], ['assigned_to' => $technician->id]);
        $this->repairWithLog($device, '別人的機密案件', 'assigned', [], ['assigned_to' => $other->id]);

        $this->get(route('device-profile.show', $device))
            ->assertOk()
            ->assertSee('指派給我的案件')
            ->assertDontSee('別人的機密案件')
            ->assertSee('另有 1 張報修單因權限限制無法在此顯示');
    }

    public function test_ng_result_creates_a_repair_that_is_traceable_from_the_device_profile(): void
    {
        $this->actingAs($admin = $this->makeUser('admin'));
        $device = $this->makeDevice('T-REP-NG');
        $order = MaintenanceOrder::create([
            'maintenance_plan_id' => $this->makePlan($device)->id,
            'device_id' => $device->id,
            'device_category_id' => $device->device_category_id,
            'source' => MaintenanceOrder::SOURCE_PERIODIC,
            'status' => MaintenanceOrder::STATUS_IN_PROGRESS,   // 已確認派工
            'assigned_to' => $admin->id,
            'scheduled_date' => now()->toDateString(),
        ]);
        $order->forceFill(['created_at' => now()->subYear()])->save();   // 執行時間不能早於工單建立時間

        $this->post(route('maintenance-orders.results.store', $order), [
            'result' => 'ng',
            'executed_at' => '2026-10-07 08:30:00',
            'note' => '風扇異音',
            'ng_device_ids' => [$device->id],
        ])->assertRedirect();

        $repair = RepairRequest::where('device_id', $device->id)->sole();
        $this->assertSame($repair->id, MaintenanceResult::firstOrFail()->repair_request_id);

        $html = $this->get(route('device-profile.show', $device))->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, '保養 NG 轉入'));
        $this->assertStringContainsString('保養工單 #'.$order->id.' 的 NG 結果', $html);
        $this->assertStringContainsString('保養檢查 NG：T-REP-NG', $html);
    }
}
