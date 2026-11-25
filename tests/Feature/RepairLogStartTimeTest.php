<?php

namespace Tests\Feature;

use App\Models\Classroom;
use App\Models\Device;
use App\Models\DeviceCategory;
use App\Models\RepairRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\InteractsWithRolesAndUsers;
use Tests\TestCase;

/**
 * 維修紀錄的開始時間不能早於報修申請的時間（彭仕衡 20736d3 的測試，合併時保留這一段；
 * 「匯出 Excel 先預覽」改用 feature 分支原本的匯出預覽視窗，見 ListExportPreviewTest）。
 */
class RepairLogStartTimeTest extends TestCase
{
    use InteractsWithRolesAndUsers;
    use RefreshDatabase;

    public function test_repair_log_cannot_start_before_the_repair_was_requested(): void
    {
        $this->travelTo(Carbon::parse('2026-11-18 10:30:45'));
        $technician = $this->makeTechnician();
        $case = RepairRequest::factory()->create(['status' => 'assigned', 'assigned_to' => $technician->id, 'device_id' => $this->device()->id, 'created_at' => '2026-11-18 09:30:45']);
        $base = ['cause' => '壞了', 'resolution' => '修好'];

        // 比報修送出時間早 1 分鐘：被擋，而且不會留下維修紀錄。
        $this->actingAs($technician)
            ->post(route('repair-logs.store', $case), $base + ['started_at' => '2026-11-18 09:29', 'ended_at' => '2026-11-18 10:00'])
            ->assertSessionHasErrors('started_at');
        $this->assertSame(0, $case->fresh()->repairLogs()->count());
        $this->assertStringContainsString('不能早於報修申請的時間', session('errors')->first('started_at'));

        // 前一天更不行。
        $this->post(route('repair-logs.store', $case), $base + ['started_at' => '2026-11-17 09:00', 'ended_at' => '2026-11-18 10:00'])
            ->assertSessionHasErrors('started_at');

        // 同一分鐘（輸入欄位只到分鐘）可以。
        $this->post(route('repair-logs.store', $case), $base + ['started_at' => '2026-11-18 09:30', 'ended_at' => '2026-11-18 10:00'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('repairs.show', $case));
        $this->assertSame(1, $case->fresh()->repairLogs()->count());
    }

    /** 報修單要有設備：沒有設備的報修單，維修人員送出維修紀錄時必須補選設備（feature 分支的規則）。 */
    private function device(): Device
    {
        return Device::create([
            'device_code' => 'T-LOG-1',
            'device_category_id' => DeviceCategory::firstOrCreate(['name' => '測試電腦'])->id,
            'classroom_id' => Classroom::firstOrCreate(['classroom_code' => 'R-LOG'], ['campus' => '主校區', 'building' => 'A', 'floor' => '1', 'name' => '測試教室'])->id,
            'status' => 'normal',
        ]);
    }
}
