<?php

namespace Tests\Feature;

use App\Models\Classroom;
use App\Models\ClassroomReservation;
use App\Models\RepairRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithRolesAndUsers;
use Tests\TestCase;

/** 開兩個分頁各送一次：報修與空間申請都只建一筆；內容不同照常建立。 */
class DuplicateSubmitTest extends TestCase
{
    use InteractsWithRolesAndUsers;
    use RefreshDatabase;

    public function test_the_same_repair_sent_twice_is_created_once(): void
    {
        $this->actingAs($this->makeUserWithRole('teacher', '教師'));
        $payload = ['title' => '投影機沒畫面', 'description' => '開機後沒有畫面。', 'impact_level' => 'low', 'is_class_affected' => '0', 'device_note' => '走廊'];

        $this->post(route('repairs.store'), $payload)->assertSessionHas('success');
        $this->post(route('repairs.store'), $payload)->assertSessionHas('error');
        $this->assertSame(1, RepairRequest::count());

        $this->post(route('repairs.store'), ['title' => '另一個問題'] + $payload)->assertSessionHas('success');
        $this->assertSame(2, RepairRequest::count());

        // 過了 10 分鐘，同樣內容可以再報一次。
        $this->travel(11)->minutes();
        $this->post(route('repairs.store'), $payload)->assertSessionHas('success');
        $this->assertSame(3, RepairRequest::count());
    }

    public function test_the_same_reservation_sent_twice_is_created_once(): void
    {
        $room = Classroom::create(['campus' => '本', 'building' => 'A', 'floor' => '1', 'classroom_code' => 'A101', 'name' => 'A101 教室', 'is_active' => true, 'reservation_status' => 'normal']);
        $this->actingAs($this->makeUserWithRole('teacher', '教師'));
        $payload = ['classroom_id' => $room->id, 'class_name' => '一年甲班', 'reservation_date' => now()->addDays(3)->toDateString(), 'start_time' => '09:00', 'end_time' => '10:00', 'purpose' => '活動'];

        $this->post(route('reservations.store'), $payload)->assertSessionHas('success');
        $this->post(route('reservations.store'), $payload)->assertSessionHas('error');
        $this->assertSame(1, ClassroomReservation::count());

        $this->post(route('reservations.store'), ['class_name' => '二年乙班'] + $payload)->assertSessionHas('success');
        $this->assertSame(2, ClassroomReservation::count());
    }
}
