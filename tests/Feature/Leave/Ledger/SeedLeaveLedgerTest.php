<?php

namespace Tests\Feature\Leave\Ledger;

use App\Models\HRM\Leave;
use App\Models\HRM\LeaveSetting;
use App\Models\User;
use App\Services\Leave\LeaveLedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SeedLeaveLedgerTest extends TestCase
{
    use RefreshDatabase;

    /** @test */
    public function seeding_produces_correct_remaining_and_is_idempotent(): void
    {
        $u = User::factory()->create(['date_of_joining' => '2020-01-01']);
        $t = LeaveSetting::create(['type' => 'Casual', 'days' => 10, 'accrual_method' => 'annual_upfront', 'accrual_rate' => 10]);
        Leave::create(['user_id' => $u->id, 'leave_type' => $t->id, 'from_date' => '2026-02-10', 'to_date' => '2026-02-12', 'no_of_days' => 3, 'reason' => 'x', 'status' => 'approved']);

        $this->artisan('leave:seed-ledger', ['year' => 2026])->assertExitCode(0);
        $this->assertSame(7.0, app(LeaveLedgerService::class)->balance($u->id, $t->id, 2026)); // 10 - 3

        $this->artisan('leave:seed-ledger', ['year' => 2026])->assertExitCode(0); // idempotent
        $this->assertSame(7.0, app(LeaveLedgerService::class)->balance($u->id, $t->id, 2026));
    }

    /** @test */
    public function seeding_skips_approved_leaves_with_orphaned_leave_types(): void
    {
        $user = User::factory()->create(['date_of_joining' => '2020-01-01']);
        $leaveType = LeaveSetting::create(['type' => 'Legacy', 'days' => 5]);
        $leave = Leave::create([
            'user_id' => $user->id,
            'leave_type' => $leaveType->id,
            'from_date' => '2026-02-10',
            'to_date' => '2026-02-10',
            'no_of_days' => 1,
            'reason' => 'Legacy approved leave',
            'status' => 'approved',
        ]);
        $leaveType->delete();

        $this->artisan('leave:seed-ledger', ['year' => 2026, '--dry-run' => true])
            ->expectsOutputToContain('skipped_orphans=1')
            ->assertExitCode(0);

        $this->assertDatabaseMissing('leave_ledger', [
            'source_type' => 'leave',
            'source_id' => $leave->id,
        ]);
    }
}
