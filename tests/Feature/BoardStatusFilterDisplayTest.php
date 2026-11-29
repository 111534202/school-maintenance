<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithRolesAndUsers;
use Tests\TestCase;

/**
 * 主控台、教室主檔連到報修看板時帶的好幾個狀態：直接顯示在篩選列的「狀態」欄（例如「新報修、已派工」），
 * 不再寫「多個狀態」，也不另外顯示灰字說明。
 */
class BoardStatusFilterDisplayTest extends TestCase
{
    use InteractsWithRolesAndUsers;
    use RefreshDatabase;

    public function test_several_statuses_are_named_in_the_status_field(): void
    {
        $this->loginAsAnyUser();

        $this->get(route('repairs.index', ['status' => 'pending,assigned']))->assertOk()
            ->assertSee('<option value="pending,assigned" selected>新報修、已派工</option>', false)
            ->assertDontSee('多個狀態')
            ->assertDontSee('只顯示狀態為');
    }

    public function test_open_cases_from_the_classroom_list_show_as_statuses(): void
    {
        $this->loginAsAnyUser();

        $this->get(route('repairs.index', ['open' => 1]))->assertOk()
            ->assertSee('<option value="pending,assigned,in_progress,pending_review" selected>新報修、已派工、處理中、待驗收</option>', false)
            ->assertDontSee('只顯示未結案');
    }

    // 表格裡標紅的列（例如有異常設備的教室），手機清單也要標紅。
    public function test_red_rows_stay_red_in_the_phone_list(): void
    {
        $this->loginAsAnyUser();

        $this->get(route('classrooms.index'))->assertOk()->assertSee("item.classList.add('onion-item-danger')", false);
    }

    // 只有從別頁帶來的進階篩選（例如主控台折線圖的日期範圍）時，篩選列不出現「清除」；灰字那行有自己的「清除篩選」。
    public function test_filter_bar_clear_only_counts_its_own_fields(): void
    {
        $this->loginAsAnyUser();
        $clear = '<a class="btn btn-outline-secondary btn-sm" href="' . route('repairs.index') . '">清除</a>';

        $this->get(route('repairs.index', ['created_from' => '2026-11-16', 'created_to' => '2026-11-29']))->assertOk()
            ->assertDontSee($clear, false)
            ->assertSee('只顯示 2026-11-16 至 2026-11-29 新增的報修單');
        $this->get(route('repairs.index', ['keyword' => '投影機']))->assertOk()->assertSee($clear, false);
    }
}
