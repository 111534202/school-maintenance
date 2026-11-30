<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Classroom;
use App\Models\Device;
use App\Models\DeviceCategory;
use App\Models\RepairRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithRolesAndUsers;
use Tests\TestCase;

/**
 * 報修時沒有填設備：維修人員填維修紀錄時要補選設備，或勾「此設備沒有編號」確認（兩個都沒有就不能送出）。
 * 補選的設備會記到報修單上；勾選框會在操作紀錄留一筆說明。報修時已經有設備的報修單不受影響。
 */
class RepairLogDeviceRequirementTest extends TestCase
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
            'classroom_id' => $this->room->id, 'status' => 'normal',
        ]);
    }

    /** @return array{0: User, 1: RepairRequest} */
    private function caseWithoutDevice(): array
    {
        $technician = $this->makeTechnician();
        $case = RepairRequest::factory()->create([
            'status' => 'in_progress', 'assigned_to' => $technician->id, 'device_id' => null,
            'classroom_id' => null, 'device_note' => '走廊電燈', 'created_at' => now()->subDay(),
        ]);

        return [$technician, $case];
    }

    private function payload(array $extra = []): array
    {
        return $extra + [
            'cause' => '燈管老化', 'resolution' => '更換燈管',
            'started_at' => now()->subHour()->format('Y-m-d H:i'), 'ended_at' => now()->format('Y-m-d H:i'),
        ];
    }

    public function test_form_shows_the_device_picker_and_the_no_code_checkbox_only_when_the_case_has_no_device(): void
    {
        [$technician, $case] = $this->caseWithoutDevice();
        $this->device('DEV-0001');

        $this->actingAs($technician)->get(route('repair-logs.create', $case))->assertOk()
            ->assertSee('id="device_search"', false)
            ->assertSee('id="no_device_code"', false)
            ->assertSee('此設備沒有編號')
            ->assertSee('DEV-0001');

        $case->update(['device_id' => $this->device('DEV-0002')->id]);
        $this->get(route('repair-logs.create', $case))->assertOk()
            ->assertDontSee('id="device_search"', false)
            ->assertDontSee('id="no_device_code"', false);
    }

    public function test_cannot_submit_without_a_device_or_the_no_code_confirmation(): void
    {
        [$technician, $case] = $this->caseWithoutDevice();

        $this->actingAs($technician)->post(route('repair-logs.store', $case), $this->payload())
            ->assertSessionHasErrors('device_id');
        $this->assertStringContainsString('此設備沒有編號', session('errors')->first('device_id'));
        $this->assertSame(0, $case->fresh()->repairLogs()->count());
    }

    public function test_choosing_a_device_records_it_on_the_repair_request(): void
    {
        [$technician, $case] = $this->caseWithoutDevice();
        $device = $this->device('DEV-0001');

        $this->actingAs($technician)->post(route('repair-logs.store', $case), $this->payload(['device_id' => $device->id]))
            ->assertSessionHasNoErrors();

        $fresh = $case->fresh();
        $this->assertSame($device->id, $fresh->device_id);
        $this->assertSame($this->room->id, $fresh->classroom_id);   // 報修時沒填教室：帶上設備所在的教室
        $this->assertSame('pending_review', $fresh->status->value);
        $this->assertTrue(AuditLog::where('description', 'like', '%補上報修單的設備：DEV-0001%')->exists());
    }

    public function test_confirming_no_code_keeps_the_request_without_a_device(): void
    {
        [$technician, $case] = $this->caseWithoutDevice();

        $this->actingAs($technician)->post(route('repair-logs.store', $case), $this->payload(['no_device_code' => 1]))
            ->assertSessionHasNoErrors();

        $fresh = $case->fresh();
        $this->assertNull($fresh->device_id);
        $this->assertSame('pending_review', $fresh->status->value);
        $this->assertSame(1, $fresh->repairLogs()->count());
        $this->assertTrue(AuditLog::where('description', 'like', '%設備沒有編號%')->exists());
    }

    public function test_retired_devices_cannot_be_chosen(): void
    {
        [$technician, $case] = $this->caseWithoutDevice();
        $old = $this->device('DEV-OLD', ['status' => 'retired']);

        $this->actingAs($technician)->get(route('repair-logs.create', $case))->assertOk()->assertDontSee('DEV-OLD');
        $this->post(route('repair-logs.store', $case), $this->payload(['device_id' => $old->id]))
            ->assertSessionHasErrors('device_id');
        $this->assertNull($case->fresh()->device_id);
    }
}
