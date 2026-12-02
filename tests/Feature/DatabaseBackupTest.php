<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\User;
use App\Services\DatabaseBackup;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Concerns\InteractsWithRolesAndUsers;
use Tests\TestCase;

/**
 * 資料備份：每月 1 號凌晨 0 點自動備份、立即備份、下載、還原（還原前先自動備份）、保留天數；只有 backups.manage 能用。
 */
class DatabaseBackupTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithRolesAndUsers;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        // 測試用自己的資料夾，不碰到真正的備份。
        $this->app->useStoragePath(sys_get_temp_dir() . '/backup-test-' . uniqid());
        $this->dir = app(DatabaseBackup::class)->directory();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(dirname($this->dir, 2));
        parent::tearDown();
    }

    private function admin()
    {
        return $this->makeUserWithRole('admin', '系統管理員');
    }

    public function test_only_people_with_the_backup_permission_can_open_the_page(): void
    {
        $this->actingAs($this->makeUserWithPermissions(['parts.manage']));
        $this->get(route('backups.index'))->assertForbidden();
        $this->post(route('backups.store'))->assertForbidden();

        $this->actingAs($this->admin());
        $this->get(route('backups.index'))->assertOk()->assertSee('資料備份')->assertSee('立即備份')->assertSee('每月 1 號凌晨 0 點')
            ->assertSee('data-confirm="請問確定要立即備份目前所有資料嗎？"', false);   // 立即備份也要二次確認
    }

    public function test_back_up_now_creates_a_file_that_can_be_downloaded(): void
    {
        $this->actingAs($this->admin());
        $this->post(route('backups.store'))->assertRedirect(route('backups.index'));

        $backups = app(DatabaseBackup::class)->all();
        $this->assertCount(1, $backups);
        $this->assertSame('manual', $backups[0]['reason']);
        $this->get(route('backups.index'))->assertSee('手動備份')->assertSee('確認還原');
        $this->get(route('backups.download', $backups[0]['name']))->assertOk();
        // 下載備份會寫入操作紀錄（同步 integrate/all eed2947）。
        $this->assertDatabaseHas('audit_logs', ['action' => 'downloaded']);
        $this->get(route('backups.download', '..%2F..%2F.env'))->assertNotFound();
    }

    public function test_restore_brings_data_back_and_keeps_a_backup_of_the_current_data(): void
    {
        $this->actingAs($this->admin());
        Department::create(['name' => '資訊組', 'department_code' => 'IT']);
        $name = app(DatabaseBackup::class)->create('manual');

        // 有人亂改：改名、新增、刪除
        Department::where('department_code', 'IT')->update(['name' => '被改掉的名字']);
        Department::create(['name' => '多出來的部門', 'department_code' => 'XX']);

        $this->post(route('backups.restore', $name))->assertRedirect(route('backups.index'))->assertSessionHas('success');

        $this->assertSame('資訊組', Department::where('department_code', 'IT')->value('name'));
        $this->assertNull(Department::where('department_code', 'XX')->first());
        $this->assertTrue(app(DatabaseBackup::class)->all()->contains('reason', 'before-restore'));
    }

    public function test_restoring_as_an_account_that_is_not_in_the_backup_logs_out_instead_of_failing(): void
    {
        $first = $this->admin();
        $name = app(DatabaseBackup::class)->create('manual');

        // 備份之後才建立的管理員：還原後這個帳號就不存在了。
        $late = $this->makeUserWithRole('admin', '後來的管理員');
        $this->actingAs($late);

        $this->post(route('backups.restore', $name))
            ->assertRedirect(route('login'))
            ->assertSessionHas('status');

        $this->assertGuest();
        $this->assertNull(User::find($late->id));
        $this->assertNotNull(User::find($first->id));
    }

    public function test_old_backups_are_removed_after_the_keep_days_but_the_newest_is_kept(): void
    {
        $backup = app(DatabaseBackup::class);
        foreach (['20260801-020000', '20260901-020000', '20261101-020000'] as $stamp) {
            file_put_contents("{$this->dir}/backup-{$stamp}-scheduled.json.gz", gzencode('{"tables":{}}'));
        }
        $this->travelTo('2026-11-09 03:00:00');

        $this->assertSame(2, $backup->prune(30));
        $this->assertSame(['backup-20261101-020000-scheduled.json.gz'], $backup->all()->pluck('name')->all());

        // 全部都過期時，最新的一份仍然保留；0 天＝永遠不刪。
        $this->travelTo('2027-06-01 03:00:00');
        $this->assertSame(0, $backup->prune(30));
        $this->assertSame(0, $backup->prune(0));
        $this->assertCount(1, $backup->all());
    }

    public function test_keep_days_can_be_changed_on_the_page(): void
    {
        $this->actingAs($this->admin());
        $this->assertSame(180, app(DatabaseBackup::class)->keepDays());   // 預設約半年

        $this->post(route('backups.settings'), ['keep_days' => 180])->assertRedirect(route('backups.index'));
        $this->assertSame(180, app(DatabaseBackup::class)->keepDays());
        $this->post(route('backups.settings'), ['keep_days' => -1])->assertSessionHasErrors('keep_days');
    }

    public function test_backups_are_scheduled_on_the_first_of_every_month_at_midnight(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains($e->command ?? '', 'backup:run'));
        $this->assertNotNull($event);
        $this->assertSame('0 0 1 * *', $event->expression);   // 每月 1 號 00:00
    }
}
