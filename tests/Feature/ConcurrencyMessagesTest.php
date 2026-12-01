<?php

namespace Tests\Feature;

use App\Models\Part;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\InteractsWithRolesAndUsers;
use Tests\TestCase;

/** 同時操作撞車：給中文提示，不出現系統錯誤頁。 */
class ConcurrencyMessagesTest extends TestCase
{
    use InteractsWithRolesAndUsers;
    use RefreshDatabase;

    public function test_a_database_collision_returns_to_the_form_with_a_message(): void
    {
        Route::post('/_collision', function () {
            throw new UniqueConstraintViolationException('sqlite', 'insert', [], new \Exception('duplicate'));
        })->middleware('web');

        $this->from('/dashboard')->post('/_collision', ['name' => '保留的內容', 'password' => 'x'])
            ->assertRedirect('/dashboard')
            ->assertSessionHas('error')
            ->assertSessionHasInput('name', '保留的內容');
        $this->assertNull(old('password'));
    }

    public function test_adding_a_part_survives_a_code_taken_at_the_same_moment(): void
    {
        $this->actingAs($this->makeUserWithRole('admin', '系統管理員'));
        $taken = false;
        // 模擬另一個人剛好先用掉這次取到的自動編號。
        Part::creating(function (Part $part) use (&$taken): void {
            if (! $taken) {
                $taken = true;
                DB::table('parts')->insert(['part_code' => $part->part_code, 'name' => '別人的', 'unit' => '個', 'current_stock' => 0, 'safety_stock' => 0]);
            }
        });

        $this->post(route('parts.store'), ['name' => '我的零件', 'unit' => '個', 'safety_stock' => 0, 'current_stock' => 0])
            ->assertSessionHas('success');

        $this->assertDatabaseHas('parts', ['name' => '我的零件']);
    }
}
