<?php

namespace Tests\Feature;

use App\Models\RepairRequest;
use App\Support\RepairExportColumns;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithRolesAndUsers;
use Tests\TestCase;

/** 報修人清單裡的已取消案件：排最後、不算逾時、不影響主控台點進來的筆數。 */
class CancelledRepairListTest extends TestCase
{
    use InteractsWithRolesAndUsers;
    use RefreshDatabase;

    public function test_cancelled_cases_are_last_never_overdue_and_left_out_of_drilldowns(): void
    {
        $student = $this->makeUserWithRole('student', '學生');
        $cancelled = RepairRequest::factory()->create(['title' => 'CASE-CANCELLED', 'status' => 'assigned', 'requester_id' => $student->id, 'scheduled_at' => now()->subDays(2)]);
        $cancelled->delete();
        RepairRequest::factory()->create(['title' => 'CASE-OPEN', 'status' => 'pending', 'requester_id' => $student->id, 'created_at' => now()->subDay()]);
        $this->actingAs($student);

        $this->get(route('repairs.index'))->assertOk()->assertSeeInOrder(['CASE-OPEN', 'CASE-CANCELLED']);
        foreach ([['open' => 1], ['status' => 'pending,assigned'], ['created_from' => now()->subWeek()->toDateString()]] as $filter) {
            $titles = $this->get(route('repairs.index', $filter))->assertOk()->viewData('repairRequests')->pluck('title')->all();
            $this->assertSame(['CASE-OPEN'], $titles);
        }

        $trashed = RepairRequest::withTrashed()->findOrFail($cancelled->id);
        $this->assertFalse($trashed->is_overdue);
        $this->assertSame('已取消', RepairExportColumns::values($trashed)['status']);
    }
}
