<?php

namespace Tests\Feature;

use App\Models\Classroom;
use App\Models\ClassroomReservation;
use App\Models\RepairRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 免登入查詢課表（/schedule）：沿用空間預約頁面；不顯示「我的申請」、不能送出；
 * 課表資料不透露是哪一班預約的。
 */
class GuestScheduleTest extends TestCase
{
    use RefreshDatabase;

    private function classroom(string $name = 'A101 教室'): Classroom
    {
        return Classroom::create([
            'campus' => '本校區', 'building' => 'A棟', 'floor' => '1F', 'classroom_code' => 'A101', 'name' => $name,
            'is_active' => true, 'reservation_status' => 'normal',
        ]);
    }

    public function test_login_page_links_to_the_guest_schedule(): void
    {
        $this->get(route('login'))
            ->assertOk()
            ->assertSee('>查詢課表</a>', false)
            ->assertSee(route('schedule'), false);
    }

    public function test_guest_can_open_the_schedule_without_my_requests(): void
    {
        $this->classroom('電腦教室一');

        $this->get(route('schedule'))
            ->assertOk()
            ->assertSee('查詢課表')
            ->assertSee('電腦教室一')
            ->assertSee('若需預約請先登入')
            ->assertSee(json_encode(route('schedule.timetable.week')), false)   // 課表改查免登入的網址
            ->assertSee(route('schedule.login'), false)
            ->assertDontSee('我的申請')
            ->assertDontSee('id="my-requests"', false);
    }

    public function test_signed_in_users_are_sent_to_the_reservation_page(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get(route('schedule'))->assertRedirect(route('reservations.create'));
    }

    public function test_guest_timetable_hides_which_class_reserved(): void
    {
        $classroom = $this->classroom();
        $date = now()->addDays(7)->startOfWeek()->addDay();
        $reservation = ClassroomReservation::create([
            'classroom_id' => $classroom->id,
            'requester_id' => User::factory()->create()->id,
            'class_name' => '資五孝',
            'reservation_date' => $date->toDateString(),
            'start_time' => '08:10',
            'end_time' => '09:00',
            'purpose' => '班級活動',
            'status' => 'approved',
        ]);
        $reservation->slots()->create(['reservation_date' => $date->toDateString(), 'start_time' => '08:10', 'end_time' => '09:00']);

        $response = $this->getJson(route('schedule.timetable.week', ['classroom_id' => $classroom->id, 'date' => $date->toDateString()]))
            ->assertOk();

        $this->assertStringNotContainsString('資五孝', $response->getContent());
        // 確認這筆預約真的有出現在課表裡（只是沒有班級名稱）。
        $reservations = collect($response->json('days'))->pluck('periods')->flatten(1)->pluck('reservations')->flatten(1);
        $this->assertNotEmpty($reservations);
        $this->assertSame('approved', $reservations->first()['status']);
        $this->assertArrayNotHasKey('class_name', $reservations->first());
    }

    /**
     * 直接貼網址開啟這個免登入課表查詢網址、沒帶 classroom_id／date 時，不能無限重新導向
     * （同 ClassroomReservationTest::test_opening_the_timetable_urls_directly_without_params...）。
     */
    public function test_opening_the_public_timetable_url_directly_without_params_redirects_instead_of_looping(): void
    {
        $this->get(route('schedule.timetable.week'))->assertRedirect(route('schedule'));
    }

    public function test_guest_cannot_submit_a_reservation(): void
    {
        $classroom = $this->classroom();

        $this->post(route('reservations.store'), ['classroom_id' => $classroom->id, 'class_name' => '資五孝'])
            ->assertRedirect(route('login'));
        $this->assertSame(0, ClassroomReservation::count());
    }

    public function test_login_button_returns_to_the_reservation_page_after_signing_in(): void
    {
        // 登入頁網址帶 next=reservation，登入時表單把它送回來，才會回到空間預約（見 LoginRedirectTest）。
        $this->get(route('schedule.login'))->assertRedirect(route('login', ['next' => 'reservation']));
    }

    // 以下兩個測試同步自 integrate/all f3a55bf：免登入時不洩漏課程班級、課名與報修單標題。
    public function test_guest_timetable_hides_course_and_class_names_but_keeps_busy_periods(): void
    {
        $classroom = $this->classroom();
        $date = now()->addDays(7)->startOfWeek()->addDay();   // 星期二
        config(['timetable.courses' => ['2.A101.1' => ['class_name' => '資五孝', 'course_name' => '程式設計']]]);
        $query = ['classroom_id' => $classroom->id, 'date' => $date->toDateString()];

        // 登入後的課表有班級與課名；免登入的沒有，但「這一節有課」仍要看得到。
        $this->actingAs(User::factory()->create());
        $this->assertStringContainsString($this->escaped('程式設計'), $this->getJson(route('reservations.timetable.week', $query))->getContent());
        auth()->logout();

        $response = $this->getJson(route('schedule.timetable.week', $query))->assertOk();
        $this->assertStringNotContainsString($this->escaped('資五孝'), $response->getContent());
        $this->assertStringNotContainsString($this->escaped('程式設計'), $response->getContent());
        $busy = collect($response->json('days'))->pluck('periods')->flatten(1)->where('is_class', true);
        $this->assertCount(1, $busy);
    }

    public function test_guest_page_does_not_show_repair_titles(): void
    {
        $classroom = $this->classroom();
        RepairRequest::factory()->create(['device_id' => null, 'classroom_id' => $classroom->id, 'title' => '王老師的筆電被偷', 'status' => 'pending']);

        // 頁面把提醒用 @json 放進程式裡，中文是跳脫過的字串。
        $this->get(route('schedule'))->assertOk()
            ->assertSee($this->escaped('有報修案件正在等待維修'), false)
            ->assertDontSee($this->escaped('王老師的筆電被偷'), false)
            ->assertDontSee('王老師的筆電被偷');
    }

    /** 中文轉成 JSON 裡的 \uXXXX 寫法（頁面與 API 回應裡的樣子）。 */
    private function escaped(string $text): string
    {
        return trim(json_encode($text), '"');
    }
}
