<?php

namespace Tests\Feature\Leave;

use App\Models\HRM\Holiday;
use App\Models\HRM\Leave;
use App\Models\HRM\LeaveSetting;
use App\Models\User;
use App\Services\Leave\LeaveOverlapService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LeaveOverlapPolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_terminal_leave_requests_do_not_block_overlapping_applications(): void
    {
        $user = User::factory()->create();
        $leaveType = LeaveSetting::factory()->create(['type' => 'Annual']);
        $date = Carbon::create(2026, 3, 2);

        foreach (['cancelled', 'rejected'] as $status) {
            Leave::create([
                'user_id' => $user->id,
                'leave_type' => $leaveType->id,
                'from_date' => $date->toDateString(),
                'to_date' => $date->toDateString(),
                'no_of_days' => 1,
                'reason' => "{$status} request",
                'status' => $status,
            ]);
        }

        $message = app(LeaveOverlapService::class)->getOverlapErrorMessage(
            (string) $user->id,
            $date,
            $date
        );

        $this->assertNull($message);
    }

    public function test_active_leave_requests_block_overlapping_applications(): void
    {
        $user = User::factory()->create();
        $leaveType = LeaveSetting::factory()->create(['type' => 'Annual']);
        $date = Carbon::create(2026, 3, 2);

        Leave::create([
            'user_id' => $user->id,
            'leave_type' => $leaveType->id,
            'from_date' => $date->toDateString(),
            'to_date' => $date->toDateString(),
            'no_of_days' => 1,
            'reason' => 'pending request',
            'status' => 'pending',
        ]);

        $message = app(LeaveOverlapService::class)->getOverlapErrorMessage(
            (string) $user->id,
            $date,
            $date
        );

        $this->assertNotNull($message);
        $this->assertStringContainsString('leave already exists', $message);
    }

    public function test_inactive_holidays_do_not_block_leave_requests(): void
    {
        $date = Carbon::create(2026, 3, 2);
        Holiday::create([
            'title' => 'Inactive holiday',
            'from_date' => $date->toDateString(),
            'to_date' => $date->toDateString(),
            'is_active' => false,
        ]);

        $message = app(LeaveOverlapService::class)->getOverlapErrorMessage(
            'employee-1',
            $date,
            $date
        );

        $this->assertNull($message);
    }
}
