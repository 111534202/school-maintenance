<?php

namespace Tests\Feature;

use App\Models\Classroom;
use App\Models\Device;
use App\Models\DeviceCategory;
use App\Models\MaintenancePlan;
use App\Models\MaintenanceResult;
use App\Models\RepairRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithRolesAndUsers;
use Tests\TestCase;

/**
 * 2026-11-30 全面檢查後修正的流程與資料問題：舊編輯頁蓋掉狀態、退回跳關、掃到的設備消失、
 * 示範資料字樣、維修時補選的設備沒有標成維修中。
 */
class DemoWeekFixesTest extends TestCase
{
    use InteractsWithRolesAndUsers;
    use RefreshDatabase;

    private Classroom $room;

    protected function setUp(): void
    {
        parent::setUp();
        $this->room = Classroom::create(['campus' => '本校區', 'building' => 'A棟', 'floor' => '1F', 'classroom_code' => 'A101', 'name' => 'A101 教室', 'is_active' => true]);
    }

    private function device(string $code, array $attrs = []): Device
    {
        return Device::create($attrs + [
            'device_code' => $code, 'device_category_id' => DeviceCategory::firstOrCreate(['name' => '投影機'])->id,
            'classroom_id' => $this->room->id, 'status' => 'normal', 'is_core' => false,
        ]);
    }

    /** @return array<string, mixed> */
    private function editPayload(Device $device, array $extra = []): array
    {
        return $extra + [
            'device_code' => $device->device_code, 'device_category_id' => $device->device_category_id,
            'classroom_id' => $device->classroom_id, 'status' => $device->status, 'is_core' => $device->is_core ? 1 : 0,
            'original_status' => $device->status, 'original_is_core' => $device->is_core ? 1 : 0,
        ];
    }

    private function admin(): User
    {
        $this->seed();

        return User::where('account', 'admin')->firstOrFail();
    }

    public function test_a_stale_edit_page_does_not_overwrite_a_newer_device_status(): void
    {
        $admin = $this->admin();
        $device = $this->device('DEV-T1', ['status' => 'repairing', 'is_core' => true]);
        $stale = $this->editPayload($device, ['brand' => '新品牌']);
        $device->update(['status' => 'normal']);   // 開著編輯頁的期間，案件驗收完成，設備恢復正常

        $this->actingAs($admin)->put(route('devices.update', $device), $stale)->assertSessionHasNoErrors();

        $this->assertSame('normal', $device->fresh()->status);
        $this->assertSame('新品牌', $device->fresh()->brand);
    }

    public function test_changing_the_status_on_a_stale_edit_page_is_refused(): void
    {
        $admin = $this->admin();
        $device = $this->device('DEV-T2', ['status' => 'repairing']);
        $stale = $this->editPayload($device, ['status' => 'disabled']);
        $device->update(['status' => 'normal']);

        $this->actingAs($admin)->put(route('devices.update', $device), $stale)->assertSessionHasErrors('status');

        $this->assertSame('normal', $device->fresh()->status);
    }

    public function test_the_edit_form_carries_the_status_it_was_opened_with(): void
    {
        $admin = $this->admin();
        $device = $this->device('DEV-T3');

        $this->actingAs($admin)->get(route('devices.edit', $device))->assertOk()
            ->assertSee('name="original_status" value="normal"', false);
        $this->put(route('devices.update', $device), $this->editPayload($device, ['status' => 'repairing']))->assertSessionHasNoErrors();
        $this->assertSame('repairing', $device->fresh()->status);
    }

    public function test_a_dispatched_case_cannot_be_rejected_back_to_in_progress(): void
    {
        $admin = $this->admin();
        $technician = User::where('account', 'repairer')->firstOrFail();
        $case = RepairRequest::factory()->create(['status' => 'assigned', 'assigned_to' => $technician->id, 'requester_id' => $admin->id]);

        $this->actingAs($admin)->post(route('repairs.reject', $case), ['rejection_reason' => '不行']);

        $this->assertSame('assigned', $case->fresh()->status->value);
        $this->assertNull($case->fresh()->rejection_reason);
    }

    public function test_the_scanned_device_survives_a_failed_submission(): void
    {
        $this->seed();
        $teacher = User::where('account', 'teacher')->firstOrFail();
        $device = Device::where('device_code', 'DEV-0002')->firstOrFail();

        $this->actingAs($teacher)->from(route('repairs.create'))
            ->followingRedirects()
            ->post(route('repairs.store'), ['title' => '投影機沒有畫面', 'description' => '', 'device_id' => $device->id])
            ->assertOk()
            ->assertSee('name="device_id" value="' . $device->id . '"', false);
    }

    public function test_demo_data_has_no_test_wording(): void
    {
        $this->seed();

        $this->assertSame(0, MaintenancePlan::where('name', 'like', '%測試%')->count());
        $this->assertSame(0, MaintenanceResult::where('note', 'like', '%測試資料%')->orWhere('note', 'like', '%刻意%')->count());
    }

    public function test_a_core_device_picked_while_logging_the_repair_is_marked_under_repair(): void
    {
        $technician = $this->makeTechnician();
        $device = $this->device('DEV-T4', ['is_core' => true]);
        $case = RepairRequest::factory()->create([
            'status' => 'in_progress', 'assigned_to' => $technician->id, 'device_id' => null,
            'classroom_id' => null, 'device_note' => '投影機', 'created_at' => now()->subDay(),
        ]);

        $this->actingAs($technician)->post(route('repair-logs.store', $case), [
            'cause' => '線材鬆脫', 'resolution' => '重新接好', 'device_id' => $device->id,
            'started_at' => now()->subHour()->format('Y-m-d H:i'), 'ended_at' => now()->format('Y-m-d H:i'),
        ])->assertSessionHasNoErrors();

        $this->assertSame('repairing', $device->fresh()->status);
        $this->assertSame('abnormal', $this->room->fresh()->reservation_status);
    }
}
