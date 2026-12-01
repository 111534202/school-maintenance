<?php

namespace Tests\Feature;

use App\Models\Classroom;
use App\Models\ClassroomReservation;
use App\Models\Device;
use App\Models\DeviceCategory;
use App\Models\MaintenanceOrder;
use App\Models\MaintenancePlan;
use App\Models\MaintenanceResult;
use App\Models\RepairRequest;
use App\Services\NgToRepairService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\InteractsWithRolesAndUsers;
use Tests\TestCase;

/** 2026-12-01 操作流程與資料錯誤除錯。 */
class FlowDataFixes1201Test extends TestCase
{
    use InteractsWithRolesAndUsers;
    use RefreshDatabase;

    private function classroom(string $code, array $attrs = []): Classroom
    {
        return Classroom::create($attrs + [
            'campus' => '本校區', 'building' => 'A棟', 'floor' => '1F', 'classroom_code' => $code, 'name' => $code . ' 教室',
            'type' => '一般教室', 'is_active' => true, 'reservation_status' => 'normal',
        ]);
    }

    private function device(string $code, Classroom $room, array $attrs = []): Device
    {
        return Device::create($attrs + [
            'device_code' => $code, 'device_category_id' => DeviceCategory::firstOrCreate(['name' => '投影機'])->id,
            'classroom_id' => $room->id, 'status' => 'normal', 'is_core' => false,
        ]);
    }

    public function test_repair_created_from_maintenance_ng_has_the_device_location_and_no_internal_code(): void
    {
        $room = $this->classroom('A101');
        $device = $this->device('DEV-NG9', $room);
        $order = MaintenanceOrder::factory()->create(['device_id' => $device->id, 'status' => MaintenanceOrder::STATUS_COMPLETED]);
        $result = MaintenanceResult::factory()->create(['maintenance_order_id' => $order->id, 'result' => 'ng', 'note' => '燈泡亮度不足', 'repair_request_id' => null]);

        app(NgToRepairService::class)->convert($result);

        $repair = RepairRequest::findOrFail($result->fresh()->repair_request_id);
        $this->assertSame($room->id, $repair->classroom_id);
        $this->assertSame($device->id, $repair->device_id);
        $this->assertStringContainsString('保養工單 #' . $order->id, $repair->description);
        $this->assertStringNotContainsString('maintenance_result', $repair->description);
    }

    public function test_an_overlong_repair_time_shows_a_message_instead_of_failing(): void
    {
        $technician = $this->makeTechnician();
        $repair = RepairRequest::factory()->create(['status' => 'in_progress', 'assigned_to' => $technician->id, 'created_at' => now()->subDays(60)]);

        $this->actingAs($technician)->post(route('repair-logs.store', $repair), [
            'cause' => '原因', 'resolution' => '處置', 'no_device_code' => '1',
            'started_at' => now()->subDays(50)->format('Y-m-d\TH:i'), 'ended_at' => now()->subMinute()->format('Y-m-d\TH:i'),
        ])->assertSessionHasErrors('ended_at');

        $this->assertSame(0, $repair->repairLogs()->count());
    }

    public function test_deleted_accounts_keep_their_names_on_old_cases(): void
    {
        $requester = $this->makeUserWithRole('teacher', '教師', ['name' => '離職老師']);
        $technician = $this->makeUserWithRole('technician', '維修人員', ['name' => '離職技師']);
        $repair = RepairRequest::factory()->create(['status' => 'assigned', 'requester_id' => $requester->id, 'assigned_to' => $technician->id]);
        $requester->delete();
        $technician->delete();
        $this->actingAs($this->makeUserWithRole('admin', '系統管理員'));

        $this->get(route('repairs.show', $repair))->assertOk()->assertSee('離職技師（帳號已刪除）')
            ->assertDontSee('報修人本人');
        $this->get(route('repairs.index'))->assertOk()->assertSee('離職技師（帳號已刪除）');
        $this->assertSame('離職老師', $repair->fresh()->requester->name);
    }

    public function test_a_disabled_device_still_opens_its_history(): void
    {
        $device = $this->device('DEV-OFF', $this->classroom('A101'), ['status' => 'disabled']);
        $device->delete();
        $this->actingAs($this->makeUserWithRole('admin', '系統管理員'));

        $this->get(route('device-profile.show', $device))->assertOk()->assertSee('DEV-OFF');
    }

    public function test_device_codes_that_would_break_links_are_rejected(): void
    {
        $room = $this->classroom('A101');
        $category = DeviceCategory::create(['name' => '投影機']);
        $this->actingAs($this->makeUserWithRole('admin', '系統管理員'));

        foreach (['PC/01', 'PC?01', 'PC#01'] as $code) {
            $this->post(route('devices.store'), ['device_code' => $code, 'device_category_id' => $category->id, 'classroom_id' => $room->id, 'status' => 'normal'])
                ->assertSessionHasErrors('device_code');
        }
        $this->assertSame(0, Device::count());
    }

    public function test_a_period_with_a_scheduled_class_cannot_be_reserved_even_by_a_forged_request(): void
    {
        $room = $this->classroom('IT-301');
        $monday = Carbon::now()->next(Carbon::MONDAY)->toDateString();
        $this->actingAs($this->makeUserWithRole('teacher', '教師'));
        $payload = fn (int $period) => [
            'classroom_id' => $room->id, 'class_name' => '一年甲班', 'reservation_date' => $monday, 'start_time' => '00:00', 'end_time' => '23:59',
            'slots' => [['reservation_date' => $monday, 'start_time' => '00:00', 'end_time' => '23:59', 'period_number' => $period]],
        ];

        $this->post(route('reservations.store'), $payload(1))->assertSessionHas('error');   // 星期一第 1 節有課
        $this->assertSame(0, ClassroomReservation::count());

        $this->post(route('reservations.store'), $payload(3))->assertSessionHas('success');   // 第 3 節是空堂
        $this->assertSame(1, ClassroomReservation::count());
    }

    public function test_a_category_used_by_a_maintenance_plan_cannot_be_deleted(): void
    {
        $category = DeviceCategory::create(['name' => '冷氣']);
        MaintenancePlan::factory()->create(['device_id' => null, 'device_category_id' => $category->id]);
        $this->actingAs($this->makeUserWithRole('admin', '系統管理員'));

        $this->delete(route('device-categories.destroy', $category))->assertSessionHas('error');

        $this->assertDatabaseHas('device_categories', ['id' => $category->id]);
    }

    public function test_restoring_a_device_that_still_waits_for_acceptance_keeps_it_under_repair(): void
    {
        $device = $this->device('DEV-WAIT', $this->classroom('A101'), ['status' => 'disabled']);
        RepairRequest::factory()->create(['status' => 'pending_review', 'device_id' => $device->id]);
        $device->delete();
        $this->actingAs($this->makeUserWithRole('admin', '系統管理員'));

        $this->patch(route('devices.restore', $device))->assertSessionHas('success');

        $this->assertSame('repairing', $device->fresh()->status);
    }

    public function test_choosing_disabled_on_the_edit_page_works_like_the_disable_button(): void
    {
        $room = $this->classroom('A101');
        $device = $this->device('DEV-EDIT', $room);
        $this->actingAs($this->makeUserWithRole('admin', '系統管理員'));

        $this->put(route('devices.update', $device), [
            'device_code' => 'DEV-EDIT', 'device_category_id' => $device->device_category_id, 'classroom_id' => $room->id,
            'status' => 'disabled', 'original_status' => 'normal',
        ])->assertSessionHas('success');

        $this->assertSoftDeleted($device);   // 停用的設備列上才有「還原」按鈕
    }

    public function test_device_lookup_does_not_prefill_an_inactive_classroom(): void
    {
        $device = $this->device('DEV-OLDROOM', $this->classroom('Z999', ['is_active' => false]));
        $this->actingAs($this->makeUserWithRole('teacher', '教師'));

        $this->getJson(route('repairs.device-lookup', ['code' => $device->device_code]))->assertOk()->assertJsonPath('classroom', null);
    }
}
