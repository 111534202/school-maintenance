<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithRolesAndUsers;
use Tests\TestCase;

/**
 * 必填欄位的欄位名右上要有紅色「*」（<span class="text-danger">*</span>），使用者送出前就知道哪些一定要填。
 */
class RequiredFieldMarkerTest extends TestCase
{
    use InteractsWithRolesAndUsers;
    use RefreshDatabase;

    private const STAR = '<span class="text-danger">*</span>';

    public function test_login_page_marks_account_and_password(): void
    {
        $this->get(route('login'))->assertOk()
            ->assertSee('帳號 ' . self::STAR, false)
            ->assertSee('密碼 ' . self::STAR, false);
    }

    /** 主檔表單：後端驗證是 required 的欄位，欄位名都要有紅色星號。 */
    public function test_master_forms_mark_their_required_fields(): void
    {
        $this->loginAsAnyUser();

        $this->get(route('classrooms.create'))->assertOk()
            ->assertSee(__('classrooms.form.campus') . ' ' . self::STAR, false)
            ->assertSee(__('classrooms.form.classroom_code') . ' ' . self::STAR, false)
            ->assertSee(__('classrooms.form.name') . ' ' . self::STAR, false)
            ->assertDontSee(__('classrooms.form.manager') . ' ' . self::STAR, false);   // 選填的不加

        $this->get(route('devices.create'))->assertOk()
            ->assertSee(__('devices.form.code') . ' ' . self::STAR, false)
            ->assertSee(__('devices.form.category') . ' ' . self::STAR, false)
            ->assertSee(__('devices.form.classroom') . ' ' . self::STAR, false);

        $this->get(route('users.create'))->assertOk()
            ->assertSee(__('users.form.account') . ' ' . self::STAR, false)
            ->assertSee(__('users.form.email') . ' ' . self::STAR, false)
            ->assertSee(__('users.form.role') . ' ' . self::STAR, false);

        $this->get(route('repairs.create'))->assertOk()
            ->assertSee(__('repair_requests.create.title_label') . ' ' . self::STAR, false)
            ->assertSee(__('repair_requests.create.description_label') . ' ' . self::STAR, false);
    }
}
