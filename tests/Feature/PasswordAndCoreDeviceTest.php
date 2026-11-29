<?php

namespace Tests\Feature;

use App\Models\Classroom;
use App\Models\Device;
use App\Services\ClassroomRepairNotices;
use App\Services\DeviceStatusService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\CreatesMaintenanceFixtures;
use Tests\TestCase;

/**
 * 兩個修正：
 * 1. 平常改密碼要先輸入目前密碼（用臨時密碼或初始密碼登入、被要求改密碼時不用）。
 * 2. 用「停用」按鈕停用核心設備，教室要暫停預約，直到設備還原。
 */
class PasswordAndCoreDeviceTest extends TestCase
{
    use CreatesMaintenanceFixtures;
    use RefreshDatabase;

    private function changePassword(array $extra = []): array
    {
        return array_merge(['password' => 'BrandNewPass9', 'password_confirmation' => 'BrandNewPass9'], $extra);
    }

    private function coreDevice(string $code = 'CORE-1'): Device
    {
        $device = $this->makeDevice($code);
        $device->update(['is_core' => true]);

        return $device;
    }

    private function roomStatus(Device $device): string
    {
        return Classroom::findOrFail($device->classroom_id)->reservation_status;
    }

    public function test_changing_the_password_requires_the_current_one(): void
    {
        $user = $this->makeUser('teacher');
        $user->forceFill(['password' => 'OldPassword1'])->save();
        $this->actingAs($user);

        $this->post(route('password.update'), $this->changePassword())->assertSessionHasErrors('current_password');
        $this->post(route('password.update'), $this->changePassword(['current_password' => 'wrong-one']))->assertSessionHasErrors('current_password');
        $this->assertTrue(Hash::check('OldPassword1', $user->fresh()->password));

        $this->post(route('password.update'), $this->changePassword(['current_password' => 'OldPassword1']))->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('BrandNewPass9', $user->fresh()->password));
    }

    public function test_a_forced_password_change_does_not_ask_for_the_current_one(): void
    {
        $user = $this->makeUser('teacher');
        $user->forceFill(['is_password_change_required' => true])->save();
        $this->actingAs($user);

        $this->get(route('password.change'))->assertOk()->assertDontSee('name="current_password"', false);
        $this->post(route('password.update'), $this->changePassword())->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('BrandNewPass9', $user->fresh()->password));
    }

    public function test_the_voluntary_change_page_shows_the_current_password_field(): void
    {
        $this->actingAs($this->makeUser('teacher'));

        $this->get(route('password.change'))->assertOk()->assertSee('name="current_password"', false);
    }

    public function test_guessing_the_current_password_is_rate_limited(): void
    {
        $this->actingAs($this->makeUser('teacher'));

        for ($i = 0; $i < 10; $i++) {
            $this->post(route('password.update'), $this->changePassword(['current_password' => 'guess-' . $i]));
        }

        $this->post(route('password.update'), $this->changePassword(['current_password' => 'guess-more']))->assertStatus(429);
    }

    public function test_disabling_a_core_device_suspends_the_classroom_until_it_is_restored(): void
    {
        $device = $this->coreDevice();
        $this->actingAs($this->makeUser('admin'));

        $this->patch(route('devices.disable', $device))->assertSessionHas('success', __('devices.flash.disabled_core', ['classroom' => '測試教室']));
        $this->assertSame('abnormal', $this->roomStatus($device));
        $this->assertTrue(ClassroomRepairNotices::isSuspended($device->classroom_id));

        // 預約頁與教室主檔都要看得出原因。
        $notices = ClassroomRepairNotices::for([$device->classroom_id])[$device->classroom_id] ?? [];
        $this->assertStringContainsString('停用', json_encode($notices, JSON_UNESCAPED_UNICODE));
        $this->get(route('classrooms.index'))->assertOk()->assertSee(__('classrooms.core_abnormal'));

        // 同一間教室別的設備有變動、重新計算時，停用中的核心設備仍然算數。
        $other = $this->makeDevice('OTHER-1');
        DeviceStatusService::updateStatus($other, 'repairing');
        DeviceStatusService::updateStatus($other, 'normal');
        $this->assertSame('abnormal', $this->roomStatus($device));

        $this->patch(route('devices.restore', $device->id));
        $this->assertSame('normal', $this->roomStatus($device));
    }

    public function test_disabling_an_ordinary_device_does_not_suspend_the_classroom(): void
    {
        $device = $this->makeDevice('PLAIN-1');
        $this->actingAs($this->makeUser('admin'));

        $this->patch(route('devices.disable', $device))->assertSessionHas('success', __('devices.flash.disabled'));
        $this->assertSame('normal', $this->roomStatus($device));
    }
}
