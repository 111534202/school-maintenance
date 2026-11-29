<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithRolesAndUsers;
use Tests\TestCase;

/**
 * 全站分頁（pagination/tb，照 feature/inventory-on-integrate-all）：電腦版一組 10 頁，手機版「‹ [頁數] / 總頁數 ›」可輸入跳頁；
 * 導覽列的返回鈕改叫「上一步」。
 */
class PagerAndBackLabelTest extends TestCase
{
    use InteractsWithRolesAndUsers;
    use RefreshDatabase;

    public function test_lists_use_the_shared_pager_with_page_jump(): void
    {
        $this->actingAs($this->makeUserWithRole('admin', '系統管理員'));
        User::factory()->count(40)->create();

        $this->get(route('users.index'))->assertOk()
            ->assertSee('class="pagination mb-0 d-none d-sm-flex" data-last-page="', false)
            ->assertSee('tb-page-jump', false)
            ->assertSee('tb-page-input', false);
    }

    public function test_navbar_back_button_says_previous_step(): void
    {
        $this->loginAsAnyUser();

        $this->get(route('repairs.index'))->assertOk()->assertSee('aria-label="上一步"', false);
    }
}
