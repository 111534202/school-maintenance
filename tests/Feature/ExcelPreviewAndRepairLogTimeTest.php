<?php

namespace Tests\Feature;

use App\Models\RepairRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\InteractsWithRolesAndUsers;
use Tests\TestCase;

/**
 * 1. 維修紀錄的開始時間不能早於報修申請的時間。
 * （列表頁「匯出 Excel」的預覽改用 layouts/partials/export-preview，測試見 ListExportPreviewTest。）
 */
class ExcelPreviewAndRepairLogTimeTest extends TestCase
{
    use InteractsWithRolesAndUsers;
    use RefreshDatabase;

    public function test_repair_log_cannot_start_before_the_repair_was_requested(): void
    {
        $this->travelTo(Carbon::parse('2026-11-18 10:30:45'));
        $technician = $this->makeTechnician();
        $case = RepairRequest::factory()->create(['status' => 'in_progress', 'assigned_to' => $technician->id, 'created_at' => '2026-11-18 09:30:45']);
        $base = ['cause' => '壞了', 'resolution' => '修好', 'no_device_code' => 1];   // 報修單沒有設備：勾「此設備沒有編號」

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

    public function test_repair_log_form_limits_the_start_time_to_after_the_request(): void
    {
        $technician = $this->makeTechnician();
        $case = RepairRequest::factory()->create(['status' => 'in_progress', 'assigned_to' => $technician->id, 'created_at' => '2026-11-18 09:30:45']);

        $this->actingAs($technician)->get(route('repair-logs.create', $case))
            ->assertOk()
            ->assertSee('min="2026-11-18T09:30"', false);
    }
}
