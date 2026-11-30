<?php

namespace Tests\Feature;

use App\Models\RepairRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\InteractsWithRolesAndUsers;
use Tests\TestCase;

/**
 * 1. 派工的預計處理時間不能早於「選擇的當下」（不然一送出就逾時）；重新指派時沒改原本的時間可以照樣送出。
 * 2. 對話框裡的報修單送出（修改、派工）後留在對話框：外層頁面遇到同一類頁面（/repairs/...）就在對話框裡顯示結果。
 * 3. 維修紀錄的勾選框文字是「此設備沒有編號，不補選設備」。
 */
class DispatchScheduledTimeAndModalTest extends TestCase
{
    use InteractsWithRolesAndUsers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Carbon::setTestNow('2026-11-30 12:33:20');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_scheduled_time_cannot_be_earlier_than_now(): void
    {
        $admin = $this->makeUserWithRole('admin', '系統管理員');
        $technician = $this->makeTechnician();
        $case = RepairRequest::factory()->create(['status' => 'pending', 'created_at' => '2026-11-30 11:57:00']);

        // 晚於報修送出、但早於現在：不行（一送出就逾時）。
        $this->actingAs($admin)
            ->post(route('repairs.assign', $case), ['assigned_to' => $technician->id, 'scheduled_at' => '2026-11-30T12:32'])
            ->assertSessionHasErrors('scheduled_at');
        $this->assertStringContainsString('不能早於現在', session('errors')->first('scheduled_at'));
        $this->assertSame('pending', $case->fresh()->status->value);

        // 現在這一分鐘可以。
        $this->post(route('repairs.assign', $case), ['assigned_to' => $technician->id, 'scheduled_at' => '2026-11-30T12:33'])
            ->assertSessionHasNoErrors();
        $this->assertSame('assigned', $case->fresh()->status->value);
    }

    public function test_assign_form_starts_at_the_current_minute(): void
    {
        $admin = $this->makeUserWithRole('admin', '系統管理員');
        $case = RepairRequest::factory()->create(['status' => 'pending', 'created_at' => '2026-11-30 11:57:00']);

        $this->actingAs($admin)->get(route('repairs.show', $case))->assertOk()
            ->assertSee('id="scheduled_at" name="scheduled_at" min="2026-11-30T12:33"', false);
    }

    public function test_reassigning_without_changing_a_past_scheduled_time_is_allowed(): void
    {
        $admin = $this->makeUserWithRole('admin', '系統管理員');
        $old = $this->makeTechnician('原維修人員');
        $new = $this->makeTechnician('新維修人員');
        $case = RepairRequest::factory()->create([
            'status' => 'assigned', 'assigned_to' => $old->id,
            'created_at' => '2026-11-29 09:00:00', 'scheduled_at' => '2026-11-29 10:00:00',
        ]);

        $this->actingAs($admin)
            ->post(route('repairs.reassign', $case), ['assigned_to' => $new->id, 'scheduled_at' => '2026-11-29T10:00'])
            ->assertSessionHasNoErrors();
        $this->assertSame($new->id, $case->fresh()->assigned_to);

        // 改成另一個過去的時間就不行。
        $this->post(route('repairs.reassign', $case), ['assigned_to' => $old->id, 'scheduled_at' => '2026-11-29T11:00'])
            ->assertSessionHasErrors('scheduled_at');
    }

    public function test_modal_success_inside_the_same_section_stays_in_the_modal(): void
    {
        $this->loginAsAnyUser();

        $this->get(route('repairs.index'))->assertOk()
            ->assertSee('firstSegment(done) === firstSegment(shown)', false);
    }

    public function test_no_device_code_checkbox_text(): void
    {
        $technician = $this->makeTechnician();
        $case = RepairRequest::factory()->create(['status' => 'in_progress', 'assigned_to' => $technician->id, 'device_id' => null]);

        $this->actingAs($technician)->get(route('repair-logs.create', $case))->assertOk()
            ->assertSee('此設備沒有編號，不補選設備')
            ->assertDontSee('例如電燈、門窗），不補選設備');
    }
}
