<?php

namespace Tests\Feature;

use App\Exports\LowStockPartsExport;
use App\Models\Classroom;
use App\Models\MaintenanceOrder;
use App\Models\MaintenanceResult;
use App\Models\Part;
use App\Models\RepairRequest;
use App\Services\NgToRepairService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Maatwebsite\Excel\Excel as ExcelWriter;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Concerns\CreatesMaintenanceFixtures;
use Tests\Concerns\CreatesReservations;
use Tests\TestCase;

/** 獨立檢查（2026-12-02）發現後的修正。 */
class AuditFollowUpTest extends TestCase
{
    use CreatesMaintenanceFixtures;
    use CreatesReservations;
    use RefreshDatabase;

    public function test_a_technician_cannot_open_or_convert_the_ng_result_of_someone_elses_order(): void
    {
        $device = $this->makeDevice('NG-OTHER');
        $technician = $this->makeUser('technician');
        $other = $this->makeUser('technician');
        $order = MaintenanceOrder::factory()->create(['device_id' => $device->id, 'assigned_to' => $other->id, 'status' => MaintenanceOrder::STATUS_COMPLETED]);
        $result = MaintenanceResult::factory()->create(['maintenance_order_id' => $order->id, 'result' => 'ng', 'note' => '別人的異常', 'repair_request_id' => null]);

        $this->actingAs($technician)->get(route('repairs.create', ['from_result' => $result->id]))->assertOk()->assertDontSee('別人的異常');
        $this->post(route('repairs.store'), ['title' => 't', 'description' => 'd', 'impact_level' => 'low', 'is_class_affected' => 0, 'device_id' => $device->id, 'maintenance_result_id' => $result->id]);
        $this->assertNull($result->fresh()->repair_request_id);

        // 自己的工單照常可以。
        $order->update(['assigned_to' => $technician->id]);
        $this->get(route('repairs.create', ['from_result' => $result->id]))->assertOk()->assertSee('別人的異常');
    }

    public function test_excel_exports_keep_a_zero_instead_of_a_blank_cell(): void
    {
        $part = Part::create(['part_code' => 'ZERO-1', 'name' => '零庫存零件', 'unit' => '個', 'safety_stock' => 3, 'current_stock' => 0]);

        $raw = Excel::raw(new LowStockPartsExport(collect([$part])), ExcelWriter::XLSX);
        $path = tempnam(sys_get_temp_dir(), 'xl') . '.xlsx';
        file_put_contents($path, $raw);
        $sheet = IOFactory::load($path)->getActiveSheet();
        unlink($path);

        $this->assertSame(0, $sheet->getCell('E2')->getValue());
        $this->assertSame(3, $sheet->getCell('H2')->getValue());
    }

    public function test_a_technician_gets_403_instead_of_a_redirect_for_a_finished_order_that_is_not_theirs(): void
    {
        $technician = $this->makeUser('technician');
        $other = $this->makeUser('technician');
        $order = MaintenanceOrder::factory()->create(['assigned_to' => $other->id, 'status' => MaintenanceOrder::STATUS_COMPLETED]);

        $this->actingAs($technician)->get(route('maintenance-orders.results.create', $order))->assertForbidden();
        $this->post(route('maintenance-orders.results.store', $order), ['result' => 'ok', 'executed_at' => now()->format('Y-m-d\\TH:i')])->assertForbidden();
    }

    public function test_the_completion_rate_only_counts_orders_the_viewer_may_see(): void
    {
        $technician = $this->makeUser('technician');
        $other = $this->makeUser('technician');
        MaintenanceOrder::factory()->create(['assigned_to' => $technician->id, 'status' => MaintenanceOrder::STATUS_COMPLETED, 'scheduled_date' => now()]);
        MaintenanceOrder::factory()->count(2)->create(['assigned_to' => $other->id, 'status' => MaintenanceOrder::STATUS_PENDING, 'scheduled_date' => now()]);

        $this->actingAs($technician)->getJson(route('maintenance-completion-rate.index'))->assertOk()->assertJsonPath('total', 1);
        $this->actingAs($this->makeUser('admin'))->getJson(route('maintenance-completion-rate.index'))->assertOk()->assertJsonPath('total', 3);
    }

    public function test_role_and_department_forms_call_the_description_field_description_not_fault_description(): void
    {
        $this->actingAs($this->makeUser('admin'));
        $long = str_repeat('字', 300);

        $this->post(route('roles.store'), ['name' => '新身分', 'description' => $long])->assertSessionHasErrors('description');
        $this->assertStringContainsString('說明', session('errors')->first('description'));
        $this->assertStringNotContainsString('故障描述', session('errors')->first('description'));

        $this->post(route('departments.store'), ['name' => '新單位', 'description' => $long, 'is_active' => 1])->assertSessionHasErrors('description');
        $this->assertStringNotContainsString('故障描述', session('errors')->first('description'));
    }

    public function test_a_dispatcher_without_the_reservation_permission_does_not_see_class_names_in_the_repair_timetable(): void
    {
        Carbon::setTestNow('2026-11-02 08:00:00');
        $this->actingAs($this->makeUser('executive'));
        $room = Classroom::create(['campus' => '本', 'building' => 'A', 'floor' => '3', 'classroom_code' => 'IT-301', 'name' => '資訊教室一']);
        $this->makeReservation(['classroom_id' => $room->id, 'requester_id' => $this->makeUser('teacher')->id, 'class_name' => '資九忠',
            'reservation_date' => '2026-11-03', 'start_time' => '09:10', 'end_time' => '10:00', 'status' => 'approved']);
        $repair = RepairRequest::factory()->create(['status' => 'pending', 'classroom_id' => $room->id]);

        $body = $this->getJson(route('repairs.timetable', [$repair, 'date' => '2026-11-04']))->assertOk()->json();

        $this->assertStringNotContainsString('資九忠', json_encode($body, JSON_UNESCAPED_UNICODE));
        $this->assertSame('approved', $body['days'][1]['periods'][2]['reservations'][0]['status']);   // 仍看得到「已借用」
        Carbon::setTestNow();
    }

    public function test_cancelling_the_repair_made_from_a_maintenance_ng_puts_the_result_back_to_pending(): void
    {
        $admin = $this->makeUser('admin');
        $device = $this->makeDevice('NGC-1');
        $order = MaintenanceOrder::factory()->create(['device_id' => $device->id, 'assigned_to' => $admin->id, 'status' => MaintenanceOrder::STATUS_COMPLETED]);
        $result = MaintenanceResult::factory()->create(['maintenance_order_id' => $order->id, 'result' => 'ng', 'note' => '風扇異音', 'repair_request_id' => null]);
        app(NgToRepairService::class)->convert($result);
        $repair = RepairRequest::findOrFail($result->fresh()->repair_request_id);

        $this->actingAs($admin)->delete(route('repairs.destroy', $repair))->assertRedirect();

        $fresh = $result->fresh();
        $this->assertNull($fresh->repair_request_id);
        $this->assertSame(MaintenanceResult::NG_CONVERSION_PENDING, $fresh->ng_conversion_status);
        // 又出現在「待轉報修」，可以重新建單。
        $this->get(route('repairs.create', ['from_result' => $result->id]))->assertOk()->assertSee('風扇異音');
    }
}
