<?php

namespace Tests\Feature;

use App\Models\MaintenanceOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Concerns\CreatesMaintenanceFixtures;
use Tests\TestCase;

/** 維修人員只看得到指派給自己的保養工單（清單、單張、結果、照片、匯出、設備履歷）。 */
class MaintenanceOrderVisibilityTest extends TestCase
{
    use CreatesMaintenanceFixtures;
    use RefreshDatabase;

    public function test_a_technician_only_sees_orders_assigned_to_them(): void
    {
        $device = $this->makeDevice('VIS-1');
        $technician = $this->makeUser('technician');
        $other = $this->makeUser('technician');
        $mine = $this->order($device, $technician);
        $theirs = $this->order($device, $other);
        $unassigned = $this->order($device, null);

        $this->actingAs($other)->post(route('maintenance-orders.results.store', $theirs), [
            'result' => 'ok', 'executed_at' => now()->format('Y-m-d\TH:i'), 'attachments' => [UploadedFile::fake()->image('theirs.jpg')],
        ])->assertRedirect();
        $photo = $theirs->fresh()->result->attachments->first();

        $this->actingAs($technician);
        $page = $this->get(route('maintenance-orders.index'))->assertOk();
        $this->assertSame([$mine->id], $page->viewData('orders')->pluck('id')->all());
        $this->assertSame([$mine->id], $page->viewData('exportOrders')->pluck('id')->all());
        $this->get(route('maintenance-orders.show', $mine))->assertOk();
        foreach ([$theirs, $unassigned] as $order) {
            $this->get(route('maintenance-orders.show', $order))->assertForbidden();
        }
        $this->get(route('maintenance-orders.results.show', $theirs))->assertForbidden();
        $this->get(route('attachments.show', $photo))->assertForbidden();
        $this->get(route('device-profile.show', $device))->assertOk()
            ->assertSee(route('maintenance-orders.show', $mine), false)
            ->assertDontSee(route('maintenance-orders.show', $theirs), false)
            ->assertSee('另有 2 筆保養工單不是指派給你的');
    }

    public function test_managers_and_view_only_roles_still_see_every_order(): void
    {
        $device = $this->makeDevice('VIS-2');
        $this->order($device, $this->makeUser('technician'));
        $this->order($device, null);

        foreach (['admin', 'it_manager', 'executive'] as $slug) {
            $this->actingAs($this->makeUser($slug));
            $this->assertCount(2, $this->get(route('maintenance-orders.index'))->assertOk()->viewData('orders')->items(), $slug);
        }
    }

    private function order($device, ?User $assignee): MaintenanceOrder
    {
        $order = $this->makeOpenOrder($device, dueInDays: 1);
        $order->update(['assigned_to' => $assignee?->id]);

        return $order;
    }
}
