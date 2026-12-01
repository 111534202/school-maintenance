<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Device;
use App\Models\MaintenanceItem;
use App\Models\MaintenancePlan;
use App\Models\MaintenanceResult;
use App\Models\Part;
use App\Models\RepairLog;
use App\Models\RepairRequest;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 2026-11-30 全面檢查後修正的項目：示範保養資料、改密碼入口、超長說明、看不到的報修單連結、登入欄位格式。
 */
class PreDemoFixesTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $account): User
    {
        return User::where('account', $account)->firstOrFail();
    }

    public function test_demo_maintenance_plans_are_readable_and_only_on_usable_devices(): void
    {
        $this->seed();

        foreach (MaintenanceItem::all() as $item) {
            $this->assertDoesNotMatchRegularExpression('/-\d+$/', $item->name);
            $this->assertMatchesRegularExpression('/\p{Han}/u', (string) $item->description);
        }

        $plans = MaintenancePlan::with(['device', 'maintenanceItems'])->get();
        $this->assertCount(9, $plans);   // 4 筆一般示範計畫 + 5 筆有保養歷史的每月保養
        foreach ($plans as $plan) {
            $this->assertNotEmpty($plan->maintenanceItems, $plan->name);
            if ($plan->device_id !== null) {
                $this->assertTrue(Device::canBeMaintained($plan->device_id), $plan->name);
            }
        }
        $this->assertSame('DEV-0002', MaintenancePlan::where('name', '投影機季保養')->firstOrFail()->device->device_code);
    }

    public function test_every_page_header_links_to_the_change_password_page(): void
    {
        $this->seed();

        foreach (['admin', 'teacher', 'student'] as $account) {
            $this->actingAs($this->user($account))->get(route('dashboard'))
                ->assertOk()
                ->assertSee('href="' . route('password.change') . '"', false);
        }
    }

    public function test_a_very_long_audit_description_is_cut_to_fit_the_column(): void
    {
        AuditLogger::log('created', null, [], str_repeat('長', 600));

        $description = AuditLog::latest('id')->firstOrFail()->description;
        $this->assertSame(255, mb_strlen($description));
        $this->assertStringEndsWith('…', $description);
    }

    public function test_login_rejects_a_password_that_is_not_text(): void
    {
        $this->seed();

        foreach (['admin', 'no-such-account'] as $account) {
            $this->from(route('login'))->post(route('login'), ['login' => $account, 'password' => ['x']])
                ->assertRedirect(route('login'))
                ->assertSessionHasErrors('password');
        }
    }

    public function test_part_history_and_cost_analysis_do_not_link_to_tickets_the_viewer_cannot_open(): void
    {
        $this->seed();
        $it = $this->user('it_manager');
        $log = RepairLog::with('repairRequest')->get()->first(fn (RepairLog $log) => ! $it->can('view', $log->repairRequest));
        $this->assertNotNull($log);
        $part = Part::firstOrFail();
        $log->partUsages()->create(['part_id' => $part->id, 'part_purchase_id' => $part->purchases()->value('id'), 'quantity' => 1, 'unit_price' => 100]);
        $repair = $log->repairRequest;
        $url = '"' . route('repairs.show', $repair) . '"';

        foreach ([route('parts.show', $part), route('repair-cost-analysis.index')] as $page) {
            $this->actingAs($it)->get($page)->assertOk()->assertDontSee($url, false);
            $this->actingAs($this->user('admin'))->get($page)->assertOk()->assertSee($url, false);
        }
    }

    public function test_a_repair_link_is_only_offered_to_people_who_can_open_it(): void
    {
        $this->seed();
        $result = MaintenanceResult::where('result', MaintenanceResult::RESULT_NG)->firstOrFail();
        $repair = RepairRequest::query()->whereNull('assigned_to')->firstOrFail();
        $result->update(['ng_conversion_status' => MaintenanceResult::NG_CONVERSION_CONVERTED, 'repair_request_id' => $repair->id]);
        $href = 'href="' . route('repairs.show', $repair) . '"';

        $this->assertFalse($this->user('repairer')->can('view', $repair));
        $result->maintenanceOrder()->update(['assigned_to' => $this->user('repairer')->id]);

        foreach ([
            route('maintenance-orders.show', $result->maintenance_order_id),
            route('maintenance-orders.results.show', $result->maintenance_order_id),
        ] as $url) {
            $this->actingAs($this->user('repairer'))->get($url)->assertOk()
                ->assertSee('報修單 #' . $repair->id)->assertDontSee($href, false);
            $this->actingAs($this->user('admin'))->get($url)->assertOk()->assertSee($href, false);
        }
    }
}
