<?php

namespace Tests\Feature;

use App\Models\Classroom;
use App\Models\Device;
use App\Models\DeviceCategory;
use App\Models\RepairRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithRolesAndUsers;
use Tests\TestCase;

/**
 * 照 feature/inventory-on-integrate-all：
 * 1. 維修案件看板排序：逾時的最上面（影響上課的先、逾時越久越前）→ 還在處理的 → 已結束的；同組依送出時間新到舊。
 * 2. 看板欄位「設備／發現地點」；新增報修的「發現地點」可以和設備登記的教室不同，不同時要勾確認框。
 * 3. 新增報修的設備欄是可搜尋的下拉清單（列出還在使用的設備）。
 */
class RepairFoundLocationAndBoardSortTest extends TestCase
{
    use InteractsWithRolesAndUsers;
    use RefreshDatabase;

    private function classroom(string $code): Classroom
    {
        return Classroom::create([
            'campus' => '本校區', 'building' => 'A棟', 'floor' => '1F', 'classroom_code' => $code, 'name' => $code . ' 教室',
            'type' => '一般教室', 'is_active' => true, 'reservation_status' => 'normal',
        ]);
    }

    private function device(string $code, Classroom $room, array $attrs = []): Device
    {
        return Device::create($attrs + [
            'device_code' => $code, 'device_category_id' => DeviceCategory::firstOrCreate(['name' => '投影機'])->id,
            'classroom_id' => $room->id, 'status' => 'normal',
        ]);
    }

    private function payload(array $extra = []): array
    {
        return $extra + ['title' => '投影機沒畫面', 'description' => '開機後沒有畫面。', 'impact_level' => 'low', 'is_class_affected' => '0'];
    }

    public function test_board_puts_overdue_cases_first_then_open_then_closed(): void
    {
        $this->actingAs($this->makeUserWithRole('admin', '系統管理員'));
        RepairRequest::factory()->create(['title' => 'CLOSED-NEWEST', 'status' => 'completed', 'created_at' => now()->subMinutes(5)]);
        RepairRequest::factory()->create(['title' => 'OPEN-NEW', 'status' => 'pending', 'created_at' => now()->subHour()]);
        RepairRequest::factory()->create(['title' => 'OVERDUE-OLD', 'status' => 'assigned', 'scheduled_at' => now()->subDays(3), 'created_at' => now()->subDays(4)]);
        RepairRequest::factory()->create(['title' => 'OVERDUE-CLASS', 'status' => 'pending_review', 'is_class_affected' => true, 'scheduled_at' => now()->subHour(), 'created_at' => now()->subDays(2)]);

        $this->get(route('repairs.index'))->assertOk()
            ->assertSeeInOrder(['OVERDUE-CLASS', 'OVERDUE-OLD', 'OPEN-NEW', 'CLOSED-NEWEST'])
            ->assertSee('設備／發現地點');
    }

    public function test_found_location_different_from_the_device_needs_confirmation(): void
    {
        $this->actingAs($this->makeUserWithRole('teacher', '教師'));
        $home = $this->classroom('A101');
        $elsewhere = $this->classroom('B202');
        $device = $this->device('DEV-0001', $home);

        // 不同、沒勾：擋下。
        $this->post(route('repairs.store'), $this->payload(['device_id' => $device->id, 'classroom_id' => $elsewhere->id]))
            ->assertSessionHasErrors('classroom_id');
        $this->assertSame(0, RepairRequest::count());

        // 不同、有勾：可以送出，發現地點存成實際發現的那間。
        $this->post(route('repairs.store'), $this->payload(['device_id' => $device->id, 'classroom_id' => $elsewhere->id, 'location_differs_confirmed' => 1]))
            ->assertSessionHasNoErrors();
        $this->assertSame($elsewhere->id, RepairRequest::first()->classroom_id);

        // 相同：不用勾。
        $this->post(route('repairs.store'), $this->payload(['device_id' => $device->id, 'classroom_id' => $home->id]))
            ->assertSessionHasNoErrors();
    }

    public function test_create_form_has_a_searchable_device_list_and_the_found_location_picker(): void
    {
        $this->actingAs($this->makeUserWithRole('teacher', '教師'));
        $room = $this->classroom('A101');
        $this->device('DEV-0001', $room);
        $this->device('DEV-OLD', $room, ['status' => 'retired']);

        $this->get(route('repairs.create'))->assertOk()
            ->assertSee('id="device_code_options"', false)
            ->assertSee('data-code="DEV-0001"', false)
            ->assertDontSee('data-code="DEV-OLD"', false)   // 已淘汰的不列
            ->assertSee('發現地點')->assertDontSee('發現地點（選填）')
            ->assertSee('id="location_differs_confirmed"', false);
    }

    // 報修單詳細頁上方那一行是設備主檔的資料（設備＋設備所在地），維持「設備／地點」；下面另一行才是「發現地點」。
    public function test_repair_detail_keeps_device_location_wording(): void
    {
        $this->actingAs($this->makeUserWithRole('admin', '系統管理員'));
        $case = RepairRequest::factory()->create(['status' => 'pending']);

        $this->get(route('repairs.show', $case))->assertOk()
            ->assertSee('設備／地點：')
            ->assertSee('發現地點：')
            ->assertDontSee('設備／發現地點：');
    }

    // 設備詳細頁的 QR Code：標題旁的下載鈕打開小視窗（新分頁開啟、下載 JPG、下載 SVG）；不放「預覽入口頁」。
    public function test_device_qr_card_uses_the_download_dialog(): void
    {
        $this->actingAs($this->makeUserWithRole('admin', '系統管理員'));
        $device = $this->device('DEV-0001', $this->classroom('A101'));

        $this->get(route('devices.show', $device))->assertOk()
            ->assertSee('id="qrDownloadOpen"', false)
            ->assertSee('id="qrDownloadDialog"', false)
            ->assertSee('下載成 JPG')
            ->assertSee('下載成 SVG（印刷用）')
            ->assertDontSee('預覽入口頁');
    }

    // 從設備列表點開設備詳細頁時是在對話框（?modal=1）裡：對話框會把連結拿去換頁，下載連結（download 屬性）要略過，否則 JPG／SVG 下載不了。
    public function test_download_links_inside_the_popup_are_not_turned_into_navigation(): void
    {
        $this->actingAs($this->makeUserWithRole('admin', '系統管理員'));
        $device = $this->device('DEV-0001', $this->classroom('A101'));

        $this->get(route('devices.show', ['device' => $device, 'modal' => 1]))->assertOk()
            ->assertSee('id="qrDownloadJpg"', false)
            ->assertSee("if (a.hasAttribute('download')) return;", false);
    }
}
