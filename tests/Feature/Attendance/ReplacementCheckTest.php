<?php

namespace Tests\Feature\Attendance;

use App\Models\HRM\RosterDay;
use App\Models\HRM\Shift;
use App\Models\HRM\ShiftAssignment;
use App\Models\User;
use App\Services\Attendance\CompOffService;
use App\Services\Attendance\Contracts\ScheduleResolver;
use App\Services\Attendance\ReplacementLeaveService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\Support\Attachments\MakesAttachments;
use Tests\TestCase;

/**
 * The replacement-leave wizard: the employee picks an earned credit (not only first-expiring-first) and the date is checked
 * as it is picked (a dry run of every rule except the document), on the web and the mobile API.
 */
class ReplacementCheckTest extends TestCase
{
    use MakesAttachments, RefreshDatabase;

    private User $employee;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-10-20 10:00:00');
        $this->fakeAttachments();
        Notification::fake();
        $this->app->forgetInstance(ScheduleResolver::class);
        $manager = User::factory()->create();
        $this->employee = User::factory()->create(['report_to' => $manager->id]);
        Permission::findOrCreate('attendance.own.view', 'web');
        $this->employee->givePermissionTo('attendance.own.view'); // the self-service gate of every attendance request route
        ShiftAssignment::factory()->create(['scope_type' => 'user', 'scope_id' => $this->employee->id, 'shift_id' => Shift::factory()->create()->id, 'effective_from' => '2026-01-01', 'anchor_date' => '2026-01-01']);
        RosterDay::create(['user_id' => $this->employee->id, 'date' => '2026-10-21', 'shift_id' => null, 'source' => 'manual', 'locked' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_the_check_runs_every_rule_without_saving(): void
    {
        $credit = app(CompOffService::class)->credit((string) $this->employee->id, 1.0, 'overtime', null, 'test', Carbon::parse('2026-10-07'));
        $this->actingAs($this->employee)->getJson('/attendance/replacement/check?date=2026-10-22&days=1')->assertOk()
            ->assertJsonPath('data.ok', true)->assertJsonPath('data.allocations.0.credit_id', $credit->id);
        $this->actingAs($this->employee)->getJson('/attendance/replacement/check?date=2026-10-21&days=1')->assertStatus(422)
            ->assertJsonValidationErrors(['date']); // a rostered rest day
        $this->actingAs($this->employee)->getJson('/attendance/replacement/check?date=2026-10-19&days=1')->assertStatus(422)
            ->assertJsonValidationErrors(['date']); // the past
        $this->assertDatabaseCount('replacement_leave_requests', 0);

        Sanctum::actingAs($this->employee);
        $this->getJson('/api/v1/attendance/replacement/check?date=2026-10-22&days=0.5')->assertOk()->assertJsonPath('data.days', 0.5);
    }

    public function test_the_chosen_credit_is_used_and_an_unavailable_one_is_refused(): void
    {
        $comp = app(CompOffService::class);
        $first = $comp->credit((string) $this->employee->id, 1.0, 'overtime', null, 'a', Carbon::parse('2026-10-07'));
        $second = $comp->credit((string) $this->employee->id, 1.0, 'overtime', null, 'b', Carbon::parse('2026-10-14'));

        $r = app(ReplacementLeaveService::class)->request((string) $this->employee->id, [
            'date' => '2026-10-22', 'days' => 1, 'credit_id' => $second->id, 'attachment_tokens' => [$this->clearToken($this->employee)],
        ]);
        $this->assertSame($second->id, $r->allocations[0]['credit_id'], 'the picked credit, not the first-expiring one');

        $this->actingAs($this->employee)->getJson('/attendance/replacement/check?date=2026-10-23&days=1&credit_id='.$second->id)->assertStatus(422)
            ->assertJsonValidationErrors(['credit_id']); // reserved by the pending request
        $this->actingAs($this->employee)->getJson('/attendance/replacement/check?date=2026-10-23&days=1')->assertOk()
            ->assertJsonPath('data.allocations.0.credit_id', $first->id);
    }
}
