<?php

namespace Tests\Feature;

use App\Models\RepairRequest;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithRolesAndUsers;
use Tests\TestCase;

/**
 * 「我的報修」：有派工、維修或驗收權限的人在看板右上角用對話框打開；沒有這些權限的人，看板本身就是我的報修。
 */
class MyRepairsTest extends TestCase
{
    use InteractsWithRolesAndUsers;
    use RefreshDatabase;

    // 有派工、維修或驗收權限的人：看板右上角有「我的報修」按鈕（在對話框打開自己提的）。
    // 沒有這些權限的人（例如學生、只能報修的帳號）：看板本身就是「我的報修」，只列自己提的，不放按鈕與「範圍」篩選。
    public function test_the_board_is_my_repairs_for_people_without_dispatch_process_or_accept_permissions(): void
    {
        $nobody = User::factory()->create(['role_id' => Role::create(['name' => '無權限', 'role_code' => 'nobody', 'is_system' => false, 'permissions' => []])->id]);
        foreach ([$this->makeUserWithRole('admin', '系統管理員'), $this->makeItManager(), $this->makeTechnician()] as $user) {
            $this->actingAs($user)->get(route('repairs.index'))->assertOk()
                ->assertSee('href="' . route('repairs.index', ['mine' => 1]) . '"', false)
                ->assertSee('data-modal-title="我的報修"', false);
        }

        foreach ([$this->makeUserWithPermissions(['repairs.create']), $nobody] as $user) {
            $this->assertTrue(\App\Http\Controllers\RepairRequestController::onlyOwnRepairs($user));
            RepairRequest::factory()->create(['title' => '自己報的-' . $user->id, 'requester_id' => $user->id]);
            RepairRequest::factory()->create(['title' => '別人報的-' . $user->id]);
            $this->actingAs($user)->get(route('repairs.index'))->assertOk()
                ->assertSee('<h1 class="tb-title">我的報修</h1>', false)
                ->assertDontSee('data-modal-title="我的報修"', false)
                ->assertDontSee('name="mine"', false)
                ->assertSee('自己報的-' . $user->id)->assertDontSee('別人報的-' . $user->id);
        }
    }

    // 選單不再有「我的報修」項目；沒有權限的人，選單上的看板連結名稱就是「我的報修」。
    public function test_menu_has_no_separate_my_repairs_item(): void
    {
        $this->actingAs($this->makeUserWithRole('admin', '系統管理員'))->get(route('dashboard'))->assertOk()
            ->assertDontSee('href="' . route('repairs.index', ['mine' => 1]) . '"', false);

        $this->actingAs($this->makeUserWithPermissions(['repairs.create']))->get(route('dashboard'))->assertOk()
            ->assertSee('我的報修')
            ->assertDontSee('href="' . route('repairs.index', ['mine' => 1]) . '"', false);
    }

    public function test_the_mine_filter_lists_only_my_own_requests_even_for_people_who_can_see_everything(): void
    {
        $admin = $this->makeUserWithRole('admin', '系統管理員');
        $teacher = $this->makeUserWithRole('teacher', '教師');
        RepairRequest::factory()->create(['title' => '管理員自己報的', 'requester_id' => $admin->id]);
        RepairRequest::factory()->create(['title' => '教師報的投影機', 'requester_id' => $teacher->id]);

        $this->actingAs($admin)->get(route('repairs.index'))->assertSee('管理員自己報的')->assertSee('教師報的投影機');
        $this->actingAs($admin)->get(route('repairs.index', ['mine' => 1]))->assertSee('管理員自己報的')->assertDontSee('教師報的投影機');
        $this->actingAs($teacher)->get(route('repairs.index', ['mine' => 1]))->assertSee('教師報的投影機')->assertDontSee('管理員自己報的');
    }

    public function test_my_repairs_in_the_dialog_shows_only_the_list(): void
    {
        $admin = $this->makeUserWithRole('admin', '系統管理員');
        RepairRequest::factory()->create(['title' => '管理員自己報的', 'requester_id' => $admin->id]);

        $this->actingAs($admin)->get(route('repairs.index', ['mine' => 1, 'modal' => 1]))->assertOk()
            ->assertSee('管理員自己報的')
            ->assertDontSee('id="repairExportModal"', false)   // 對話框裡不放匯出
            ->assertDontSee('class="filter-bar', false);        // 也不放篩選列
    }
}
