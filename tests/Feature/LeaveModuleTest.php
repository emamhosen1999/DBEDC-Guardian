<?php

namespace Tests\Feature;

use App\Models\HRM\Department;
use App\Models\HRM\Leave;
use App\Models\HRM\LeaveSetting;
use App\Models\User;
use App\Services\Attendance\Contracts\ScheduleResolver;
use App\Services\Attendance\DTO\ShiftSchedule;
use App\Services\Leave\LeaveLedgerService;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class LeaveModuleTest extends TestCase
{
    use RefreshDatabase;

    protected $user;

    protected $leaveSetting;

    protected function setUp(): void
    {
        parent::setUp();

        // Clear Spatie cached permissions
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        // Deterministic schedule: every calendar day is a working day, so the
        // server-side leave day-count equals the calendar span (no weekend exclusion
        // here — these tests assert leave-count behavior, not roster logic).
        $this->app->bind(ScheduleResolver::class, fn () => new class implements ScheduleResolver
        {
            public function resolve(int|string $userId, CarbonInterface $date): ShiftSchedule
            {
                return new ShiftSchedule(
                    start: $date->copy()->setTime(9, 0), end: $date->copy()->setTime(17, 0),
                    crossesMidnight: false, graceInMinutes: 0, graceOutMinutes: 0,
                    fullDayMinutes: 480, halfDayMinutes: 240, minPresentMinutes: 0,
                    breakMinutes: 0, isWorkingDay: true, isScheduled: true,
                );
            }
        });

        // Create a test user
        $this->user = User::factory()->create([
            'email' => 'test@example.com',
            'password' => bcrypt('password'),
        ]);

        // Assign proper permissions
        Permission::findOrCreate('leave.own.view');
        $this->user->givePermissionTo('leave.own.view');

        // Create a leave setting
        $this->leaveSetting = LeaveSetting::create([
            'type' => 'Annual Leave',
            'days' => 20,
            'eligibility' => 'All employees',
            'carry_forward' => true,
            'earned_leave' => false,
        ]);
    }

    /** @test */
    public function it_can_create_a_leave_application()
    {
        $this->actingAs($this->user);

        $leaveData = [
            'user_id' => $this->user->id,
            'leaveType' => $this->leaveSetting->type,
            'fromDate' => now()->addDays(7)->format('Y-m-d'),
            'toDate' => now()->addDays(9)->format('Y-m-d'),
            'daysCount' => 3,
            'leaveReason' => 'Need some time off for personal matters.',
        ];

        $response = $this->postJson(route('leave-add'), $leaveData);

        $response->assertStatus(201)
            ->assertJsonStructure([
                'success',
                'message',
                'leave' => [
                    'id',
                    'user_id',
                    'leave_type',
                    'from_date',
                    'to_date',
                    'no_of_days',
                    'reason',
                    'status',
                ],
            ]);

        $this->assertDatabaseHas('leaves', [
            'user_id' => $this->user->id,
            'no_of_days' => 3,
            'status' => 'approved',
        ]);
    }

    /** @test */
    public function it_can_retrieve_leave_records()
    {
        $this->actingAs($this->user);

        // Create some test leave records
        Leave::factory()->count(3)->create([
            'user_id' => $this->user->id,
            'leave_type' => $this->leaveSetting->id,
        ]);

        $response = $this->getJson(route('leaves.paginate'));

        $response->assertStatus(200)
            ->assertJsonStructure([
                'success',
                'leaves' => [
                    'data' => [
                        '*' => [
                            'id',
                            'user_id',
                            'leave_type',
                            'from_date',
                            'to_date',
                            'no_of_days',
                            'reason',
                            'status',
                        ],
                    ],
                ],
                'leavesData' => [
                    'leaveTypes',
                    'leaveCountsByUser',
                ],
            ]);
    }

    /** @test */
    public function it_can_update_a_leave_application()
    {
        $this->actingAs($this->user);

        $leave = Leave::factory()->create([
            'user_id' => $this->user->id,
            'leave_type' => $this->leaveSetting->id,
            'status' => 'New',
        ]);

        $updateData = [
            'id' => $leave->id,
            'user_id' => $this->user->id,
            'leaveType' => $this->leaveSetting->type,
            'fromDate' => now()->addDays(10)->format('Y-m-d'),
            'toDate' => now()->addDays(12)->format('Y-m-d'),
            'daysCount' => 3,
            'leaveReason' => 'Updated reason for leave request.',
            'status' => 'New',
        ];

        $response = $this->postJson(route('leave-update'), $updateData);

        $response->assertStatus(200)
            ->assertJsonStructure([
                'message',
                'leave',
            ]);

        $this->assertDatabaseHas('leaves', [
            'id' => $leave->id,
            'reason' => 'Updated reason for leave request.',
        ]);
    }

    /** @test */
    public function updating_a_leave_cannot_transfer_it_to_another_employee()
    {
        $this->actingAs($this->user);
        $otherUser = User::factory()->create();
        $leave = Leave::factory()->create([
            'user_id' => $this->user->id,
            'leave_type' => $this->leaveSetting->id,
            'status' => 'New',
        ]);

        $response = $this->postJson(route('leave-update'), [
            'id' => $leave->id,
            'user_id' => $otherUser->id,
            'leaveType' => $this->leaveSetting->type,
            'fromDate' => now()->addDays(10)->format('Y-m-d'),
            'toDate' => now()->addDays(12)->format('Y-m-d'),
            'leaveReason' => 'Updated without changing ownership.',
        ]);

        $response->assertOk();
        $this->assertDatabaseHas('leaves', [
            'id' => $leave->id,
            'user_id' => $this->user->id,
        ]);
    }

    /** @test */
    public function a_leave_manager_cannot_edit_requests_outside_their_department_scope()
    {
        $department = Department::factory()->create();
        $otherDepartment = Department::factory()->create();
        $manager = User::factory()->create(['department_id' => $department->id]);
        $department->update(['manager_id' => $manager->employee_id]);
        $employee = User::factory()->create(['department_id' => $otherDepartment->id]);
        $leave = Leave::factory()->create([
            'user_id' => $employee->id,
            'leave_type' => $this->leaveSetting->id,
            'status' => 'pending',
        ]);
        Permission::findOrCreate('leaves.manage', 'web');
        $manager->givePermissionTo('leaves.manage');

        $response = $this->actingAs($manager)->postJson(route('leave-update'), [
            'id' => $leave->id,
            'user_id' => $employee->id,
            'leaveType' => $this->leaveSetting->type,
            'fromDate' => now()->addDays(10)->format('Y-m-d'),
            'toDate' => now()->addDays(12)->format('Y-m-d'),
            'leaveReason' => 'Out-of-scope update.',
        ]);

        $response->assertForbidden();
        $this->assertDatabaseHas('leaves', [
            'id' => $leave->id,
            'status' => 'pending',
        ]);
    }

    /** @test */
    public function an_approved_leave_cannot_be_edited_or_deleted_through_self_service()
    {
        $this->actingAs($this->user);
        $leave = Leave::factory()->create([
            'user_id' => $this->user->id,
            'leave_type' => $this->leaveSetting->id,
            'status' => 'approved',
        ]);

        $updateResponse = $this->postJson(route('leave-update'), [
            'id' => $leave->id,
            'user_id' => $this->user->id,
            'leaveType' => $this->leaveSetting->type,
            'fromDate' => now()->addDays(10)->format('Y-m-d'),
            'toDate' => now()->addDays(12)->format('Y-m-d'),
            'leaveReason' => 'This change must be rejected.',
        ]);

        $updateResponse->assertStatus(422);
        $this->assertDatabaseHas('leaves', [
            'id' => $leave->id,
            'status' => 'approved',
        ]);

        $deleteResponse = $this->deleteJson(route('leave-delete'), ['id' => $leave->id]);

        $deleteResponse->assertStatus(422);
        $this->assertDatabaseHas('leaves', [
            'id' => $leave->id,
            'status' => 'approved',
        ]);
    }

    /** @test */
    public function it_can_delete_a_leave_application()
    {
        $this->actingAs($this->user);

        $leave = Leave::factory()->create([
            'user_id' => $this->user->id,
            'leave_type' => $this->leaveSetting->id,
            'status' => 'pending',
        ]);

        $response = $this->deleteJson(route('leave-delete'), [
            'id' => $leave->id,
        ]);

        $response->assertStatus(200)
            ->assertJsonStructure(['message']);

        $this->assertDatabaseMissing('leaves', [
            'id' => $leave->id,
        ]);
    }

    /** @test */
    public function it_validates_leave_application_data()
    {
        $this->actingAs($this->user);

        // Test with invalid data
        $invalidData = [
            'user_id' => 'invalid',
            'leaveType' => 'NonexistentType',
            'fromDate' => 'invalid-date',
            'toDate' => 'invalid-date',
            'daysCount' => -1,
            'leaveReason' => 'short', // Too short
        ];

        $response = $this->postJson(route('leave-add'), $invalidData);

        $response->assertStatus(422)
            ->assertJsonStructure([
                'success',
                'errors',
                'message',
            ]);
    }

    /** @test */
    public function it_handles_empty_leave_data_correctly()
    {
        $this->actingAs($this->user);

        $response = $this->getJson(route('leaves.paginate'));

        $response->assertStatus(200)
            ->assertJsonStructure([
                'success',
                'leaves',
                'leavesData',
                'message', // Should include empty state message
            ]);
    }

    /** @test */
    public function it_checks_for_overlapping_leaves()
    {
        $this->actingAs($this->user);

        // Create an existing leave
        Leave::factory()->create([
            'user_id' => $this->user->id,
            'leave_type' => $this->leaveSetting->id,
            'from_date' => now()->addDays(5),
            'to_date' => now()->addDays(7),
        ]);

        // Try to create an overlapping leave
        $overlappingData = [
            'user_id' => $this->user->id,
            'leaveType' => $this->leaveSetting->type,
            'fromDate' => now()->addDays(6)->format('Y-m-d'),
            'toDate' => now()->addDays(8)->format('Y-m-d'),
            'daysCount' => 3,
            'leaveReason' => 'This should be rejected due to overlap.',
        ];

        $response = $this->postJson(route('leave-add'), $overlappingData);

        $response->assertStatus(422)
            ->assertJsonStructure([
                'success',
                'error',
                'message',
            ]);
    }

    /** @test */
    public function it_returns_leave_balances_on_dashboard_stats_endpoint()
    {
        $this->actingAs($this->user);

        // Seed opening balance on the ledger
        app(LeaveLedgerService::class)->post(
            $this->user->id,
            $this->leaveSetting->id,
            now()->year,
            'opening',
            15.0,
            reason: 'Opening Balance'
        );

        // Consume some leave
        app(LeaveLedgerService::class)->post(
            $this->user->id,
            $this->leaveSetting->id,
            now()->year,
            'consumption',
            -3.0,
            reason: 'Vacation'
        );

        // Update leave setting type to 'Casual Leave' so it matches the dashboard filter
        $this->leaveSetting->update(['type' => 'Casual Leave']);

        $response = $this->getJson(route('leaves.stats'));

        $response->assertStatus(200)
            ->assertJsonStructure([
                'stats',
                'balances' => [
                    'casual' => [
                        'used',
                        'total',
                    ],
                    'sick',
                    'earned',
                ],
            ]);

        $this->assertEquals(3.0, $response->json('balances.casual.used'));
        $this->assertEquals(15.0, $response->json('balances.casual.total'));
    }

    /** @test */
    public function leave_view_permission_can_read_scoped_leave_list_and_stats_without_self_service_permission(): void
    {
        $manager = User::factory()->create();
        $manager->givePermissionTo(Permission::findOrCreate('leaves.view'));

        $this->actingAs($manager);

        $this->getJson(route('leaves.paginate'))->assertOk();
        $this->getJson(route('leaves.stats'))->assertOk();
        $this->postJson(route('leave-add'), [])->assertForbidden();
    }
}
