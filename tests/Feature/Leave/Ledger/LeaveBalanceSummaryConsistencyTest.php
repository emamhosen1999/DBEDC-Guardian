<?php

namespace Tests\Feature\Leave\Ledger;

use App\Models\HRM\Department;
use App\Models\HRM\Leave;
use App\Models\HRM\LeaveSetting;
use App\Models\User;
use App\Services\Leave\LeaveLedgerService;
use App\Services\Leave\LeaveQueryService;
use App\Services\Leave\LeaveSummaryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LeaveBalanceSummaryConsistencyTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_and_mobile_summaries_share_ledger_balances_and_per_type_fallbacks(): void
    {
        $year = (int) now()->year;
        $department = Department::factory()->create();
        $user = User::factory()->create(['department_id' => $department->id]);
        $annual = LeaveSetting::create(['type' => 'Annual', 'days' => 12]);
        $sick = LeaveSetting::create(['type' => 'Sick', 'days' => 6]);

        $ledger = app(LeaveLedgerService::class);
        $ledger->post($user->id, $annual->id, $year, 'opening', 8);
        $ledger->post($user->id, $annual->id, $year, 'carry_forward', 2);
        $ledger->post($user->id, $annual->id, $year, 'consumption', -1.5);
        $ledger->post($user->id, $annual->id, $year, 'consumption_reversal', 0.5);

        Leave::create([
            'user_id' => $user->id,
            'leave_type' => $annual->id,
            'from_date' => now()->startOfYear()->addDays(2)->toDateString(),
            'to_date' => now()->startOfYear()->addDays(2)->toDateString(),
            'no_of_days' => 1,
            'reason' => 'Ledger-backed approved leave.',
            'status' => 'approved',
        ]);
        Leave::create([
            'user_id' => $user->id,
            'leave_type' => $annual->id,
            'from_date' => now()->startOfYear()->addDays(3)->toDateString(),
            'to_date' => now()->startOfYear()->addDays(3)->toDateString(),
            'no_of_days' => 2,
            'reason' => 'Approved leave missing a ledger consumption.',
            'status' => 'approved',
        ]);
        Leave::create([
            'user_id' => $user->id,
            'leave_type' => $annual->id,
            'from_date' => now()->startOfYear()->addDays(4)->toDateString(),
            'to_date' => now()->startOfYear()->addDays(4)->toDateString(),
            'no_of_days' => 0.5,
            'reason' => 'Pending half day.',
            'status' => 'pending',
        ]);
        Leave::create([
            'user_id' => $user->id,
            'leave_type' => $sick->id,
            'from_date' => now()->startOfYear()->addDays(6)->toDateString(),
            'to_date' => now()->startOfYear()->addDays(6)->toDateString(),
            'no_of_days' => 0.5,
            'reason' => 'Legacy half-day leave.',
            'status' => 'approved',
        ]);

        $adminRow = app(LeaveSummaryService::class)->generateLeaveSummary([
            'year' => $year,
            'employee_id' => $user->id,
        ])['data'][0];

        $this->assertSame(16, $adminRow['total_allocated']);
        $this->assertSame(3.5, $adminRow['total_used']);
        $this->assertSame(12.5, $adminRow['total_balance']);
        $this->assertSame(10, $adminRow['Annual_allocated']);
        $this->assertSame(3, $adminRow['Annual_used']);
        $this->assertSame(7, $adminRow['Annual_remaining']);
        $this->assertSame(6, $adminRow['Sick_allocated']);
        $this->assertSame(0.5, $adminRow['Sick_used']);
        $this->assertSame(5.5, $adminRow['Sick_remaining']);

        $pendingFilteredRow = app(LeaveSummaryService::class)->generateLeaveSummary([
            'year' => $year,
            'employee_id' => $user->id,
            'status' => 'pending',
        ])['data'][0];
        $this->assertSame(3.5, $pendingFilteredRow['total_used']);
        $this->assertSame(0.5, $pendingFilteredRow['Sick_used']);
        $this->assertSame(0.5, $pendingFilteredRow['total_pending']);

        $this->actingAs($user);
        $dashboard = app(LeaveQueryService::class)->getLeaveBalancesForDashboard(
            Request::create('/leave-balances', 'GET', ['year' => $year])
        );
        $this->assertSame(['used' => 0.5, 'total' => 6.0], $dashboard['sick']);
        $this->assertSame(['used' => 3.0, 'total' => 10.0], $dashboard['earned']);

        Sanctum::actingAs($user);
        $this->getJson('/api/v1/leaves/summary?year='.$year)
            ->assertOk()
            ->assertJsonPath('data.totals.allocated', 16)
            ->assertJsonPath('data.totals.used', 3.5)
            ->assertJsonPath('data.totals.pending', 0.5)
            ->assertJsonPath('data.totals.balance', 12.5);
    }
}
