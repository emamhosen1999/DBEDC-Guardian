<?php

namespace Tests\Feature\Attendance;

use App\Models\HRM\Attendance;
use App\Models\HRM\CompOffLedger;
use App\Models\HRM\LeaveSetting;
use App\Models\HRM\OvertimeRequest;
use App\Models\HRM\RosterDay;
use App\Models\HRM\Shift;
use App\Models\HRM\ShiftAssignment;
use App\Models\User;
use App\Notifications\Attendance\OvertimeUnclaimedReminderNotification;
use App\Notifications\Attendance\TimeCorrectionDecidedNotification;
use App\Notifications\Attendance\TimeCorrectionRequestedNotification;
use App\Services\Attachments\AttachmentRejected;
use App\Services\Attendance\AttendanceReportService;
use App\Services\Attendance\Contracts\ScheduleResolver;
use App\Services\Attendance\OvertimeEligibilityService;
use App\Services\Attendance\OvertimeService;
use App\Services\Attendance\OvertimeTotals;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\Attachments\MakesAttachments;
use Tests\TestCase;

/**
 * Hourly overtime on a WORKING day (owner decision 2026-10-16, Bangladesh Labour Act s.108), next to the day claims:
 * the minutes worked beyond the rostered shift end, rounded down to 15, capped at 120 a day, claimable from 30, paid by
 * the hour, with the same document rule, approval chain, notifications and re-upload as day claims.
 *
 * Fixture (today = Tue 2026-10-20): a 09:00-17:30 day shift every day except the rostered rest day Wed 2026-10-14; a
 * night worker on 22:00-06:00.
 */
class HourlyOvertimeTest extends TestCase
{
    use MakesAttachments, RefreshDatabase;

    private User $employee;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-10-20 10:00:00');
        $this->fakeAttachments();
        Notification::fake();
        $this->app->forgetInstance(ScheduleResolver::class);

        $this->manager = User::factory()->create();
        $this->employee = User::factory()->create(['report_to' => $this->manager->id]);
        $this->employee->assignRole(Role::findOrCreate('Employee', 'web'));
        $this->assign($this->employee, Shift::factory()->create());
        RosterDay::create(['user_id' => $this->employee->id, 'date' => '2026-10-14', 'shift_id' => null, 'source' => 'manual', 'locked' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function assign(User $user, Shift $shift): void
    {
        ShiftAssignment::factory()->create(['scope_type' => 'user', 'scope_id' => $user->id, 'shift_id' => $shift->id, 'effective_from' => '2026-01-01', 'anchor_date' => '2026-01-01']);
    }

    private function punch(string $date, string $in, ?string $out, ?User $user = null, bool $outNextDay = false): void
    {
        $user ??= $this->employee;
        $outAt = $out ? Carbon::parse("$date $out") : null;
        if ($outAt && $outNextDay) {
            $outAt->addDay();
        }
        Attendance::create(['user_id' => $user->id, 'date' => $date, 'punchin' => Carbon::parse("$date $in"), 'punchout' => $outAt]);
    }

    private function check(string $date, ?User $user = null): array
    {
        $user ??= $this->employee;

        return app(OvertimeEligibilityService::class)->evaluate((string) $user->id, Carbon::parse($date));
    }

    private function claim(string $date, int $minutes, array $extra = [], ?User $user = null): OvertimeRequest
    {
        $user ??= $this->employee;

        return app(OvertimeService::class)->request((string) $user->id, ['date' => $date, 'minutes' => $minutes, 'attachment_tokens' => [$this->clearToken($user)]] + $extra);
    }

    private function refusal(callable $fn): array
    {
        try {
            $fn();
        } catch (ValidationException $e) {
            return [array_key_first($e->errors()), collect($e->errors())->flatten()->first()];
        }
        $this->fail('Expected the claim to be refused.');
    }

    // ---- eligibility ---------------------------------------------------------------------------

    public function test_a_working_day_is_an_hourly_claim_of_the_minutes_beyond_the_shift_end_rounded_down(): void
    {
        $this->punch('2026-10-16', '09:00', '19:10'); // 100 min after 17:30
        $c = $this->check('2026-10-16');
        $this->assertSame('working_day', $c['day_type']);
        $this->assertSame('hourly', $c['claim_kind']);
        $this->assertTrue($c['eligible']);
        $this->assertSame(100, $c['beyond_minutes']);
        $this->assertSame(90, $c['eligible_minutes'], 'rounded down to 15 minutes');
        $this->assertSame(['payment'], $c['compensations']);
        $this->assertSame(['min_block_minutes' => 30, 'rounding_minutes' => 15, 'daily_cap_minutes' => 120, 'document_required' => true], $c['rules']);
    }

    public function test_the_daily_cap_and_the_minimum_block_apply(): void
    {
        $this->punch('2026-10-16', '09:00', '21:00'); // 210 min after the shift end
        $this->assertSame(120, $this->check('2026-10-16')['eligible_minutes'], 'capped at 120 minutes a day');

        $this->punch('2026-10-15', '09:00', '17:58'); // 28 min -> 15 after rounding, under the 30-minute block
        $c = $this->check('2026-10-15');
        $this->assertFalse($c['eligible']);
        $this->assertSame('under_minimum_hourly', $c['code']);
        $this->assertSame(0, $c['eligible_minutes']);
        $this->assertStringContainsString('17:30', $c['message']);
    }

    public function test_the_rules_come_from_config(): void
    {
        config(['overtime_claims.hourly.rounding_minutes' => 30, 'overtime_claims.hourly.daily_cap_minutes' => 60, 'overtime_claims.hourly.min_block_minutes' => 60]);
        $this->punch('2026-10-16', '09:00', '19:10');
        $this->assertSame(60, $this->check('2026-10-16')['eligible_minutes']);
        $this->assertSame(0, app(OvertimeEligibilityService::class)->eligibleMinutes(59));
    }

    public function test_only_time_after_the_shift_end_counts_across_several_punch_pairs(): void
    {
        $this->punch('2026-10-16', '09:00', '13:00');
        $this->punch('2026-10-16', '14:00', '18:30'); // 60 min past 17:30
        $this->punch('2026-10-16', '20:00', '20:45'); // + 45 min
        $this->assertSame(105, $this->check('2026-10-16')['beyond_minutes']);
        $this->assertSame(105, $this->check('2026-10-16')['eligible_minutes']);
    }

    public function test_a_night_shift_that_crosses_midnight_counts_from_its_end_the_next_morning(): void
    {
        $night = User::factory()->create(['report_to' => $this->manager->id]);
        $this->assign($night, Shift::factory()->create(['start_time' => '22:00', 'end_time' => '06:00', 'crosses_midnight' => true]));
        $this->punch('2026-10-16', '22:00', '07:40', $night, true); // out 07:40 next day: 100 min past 06:00
        $c = $this->check('2026-10-16', $night);
        $this->assertSame(100, $c['beyond_minutes']);
        $this->assertSame(90, $c['eligible_minutes']);

        $ot = $this->claim('2026-10-16', 90, [], $night);
        $this->assertSame('working_day', $ot->claim_type);
    }

    public function test_a_missing_final_punch_out_blocks_hourly_claims_even_if_the_client_declares_an_end_time(): void
    {
        $this->punch('2026-10-16', '09:00', null);
        $c = $this->check('2026-10-16');
        $this->assertFalse($c['eligible']);
        $this->assertTrue($c['punch_out_missing']);
        $this->assertSame('punch_out_missing', $c['code']);
        $this->assertSame(__('overtime.refused.punch_out_required'), $c['message']);
        $this->assertSame('date', $this->refusal(fn () => $this->claim('2026-10-16', 90, ['declared_end_time' => '19:00']))[0]);
        $this->assertSame(0, OvertimeRequest::count());
    }

    public function test_an_open_final_session_blocks_a_claim_even_when_an_earlier_session_is_closed(): void
    {
        $this->punch('2026-10-16', '09:00', '19:00');
        $this->punch('2026-10-16', '20:00', null);

        $check = $this->check('2026-10-16');
        $this->assertTrue($check['punch_out_missing']);
        $this->assertFalse($check['eligible']);
        $this->assertSame(0, $check['eligible_minutes']);
        $this->assertSame('date', $this->refusal(fn () => $this->claim('2026-10-16', 90, ['declared_end_time' => '23:00']))[0]);
    }

    // ---- claiming ------------------------------------------------------------------------------

    public function test_the_claimed_minutes_cannot_exceed_the_eligible_minutes_and_follow_the_block_and_step(): void
    {
        $this->punch('2026-10-16', '09:00', '19:10'); // 90 eligible
        $this->assertSame(['minutes', 'You can claim at most 1 h 30 min for this day.'], $this->refusal(fn () => $this->claim('2026-10-16', 105)));
        $this->assertSame('minutes', $this->refusal(fn () => $this->claim('2026-10-16', 15))[0], 'under the 30-minute block');
        $this->assertSame(['minutes', 'Claim in steps of 15 minutes.'], $this->refusal(fn () => $this->claim('2026-10-16', 50)));
        $this->assertSame('minutes', $this->refusal(fn () => app(OvertimeService::class)->request((string) $this->employee->id, ['date' => '2026-10-16', 'attachment_tokens' => [$this->clearToken($this->employee)]]))[0]);
        $this->assertSame('compensation', $this->refusal(fn () => $this->claim('2026-10-16', 60, ['compensation' => 'replacement']))[0], 'working-day overtime is paid, never replacement leave');

        $ot = $this->claim('2026-10-16', 60);
        $this->assertSame('working_day', $ot->claim_type);
        $this->assertSame('payment', $ot->compensation);
        $this->assertSame(60, $ot->requested_minutes);
        $this->assertSame(90, $ot->eligible_minutes);
        $this->assertNull($ot->day_credit);
        $this->assertTrue($ot->isHourly());
        $this->assertSame('pending', $ot->status);
        Notification::assertSentTo($this->manager, TimeCorrectionRequestedNotification::class);
    }

    public function test_a_day_can_be_claimed_once_and_a_legacy_request_on_it_counts(): void
    {
        $this->punch('2026-10-16', '09:00', '19:10');
        $this->claim('2026-10-16', 60);
        $this->assertSame('already_claimed', $this->check('2026-10-16')['code']);
        $this->assertSame('date', $this->refusal(fn () => $this->claim('2026-10-16', 30))[0]);

        $this->punch('2026-10-15', '09:00', '19:10');
        OvertimeRequest::factory()->create(['user_id' => $this->employee->id, 'date' => '2026-10-15', 'requested_minutes' => 60]);
        $this->assertSame('already_claimed', $this->check('2026-10-15')['code'], 'a legacy minute-based request covers the same paid hours');
    }

    public function test_the_document_is_required_unless_hr_switches_it_off(): void
    {
        $this->punch('2026-10-16', '09:00', '19:10');
        try {
            app(OvertimeService::class)->request((string) $this->employee->id, ['date' => '2026-10-16', 'minutes' => 60]);
            $this->fail('A document is required.');
        } catch (AttachmentRejected) {
            $this->assertSame(0, OvertimeRequest::count());
        }

        config(['overtime_claims.hourly.document_required' => false]);
        $ot = app(OvertimeService::class)->request((string) $this->employee->id, ['date' => '2026-10-16', 'minutes' => 60]);
        $this->assertSame(0, $ot->getMedia('attachments')->count());
    }

    public function test_the_api_accepts_minutes_for_a_working_day_and_compensation_for_a_rest_day(): void
    {
        $this->punch('2026-10-16', '09:00', '19:10');
        Sanctum::actingAs($this->employee);
        $this->postJson('/api/v1/attendance/overtime', ['date' => '2026-10-16'])->assertStatus(422)->assertJsonValidationErrors(['compensation', 'attachment_tokens']);
        $token = $this->clearToken($this->employee);
        $this->getJson('/api/v1/attendance/overtime/check?date=2026-10-16')->assertOk()
            ->assertJsonPath('data.claim_kind', 'hourly')->assertJsonPath('data.eligible_minutes', 90);
        $this->postJson('/api/v1/attendance/overtime', ['date' => '2026-10-16', 'minutes' => 90, 'attachment_tokens' => [$token]])
            ->assertCreated()->assertJsonPath('data.claim_kind', 'hourly')->assertJsonPath('data.claimed_minutes', 90)->assertJsonPath('data.legacy', false);
    }

    public function test_the_api_rejects_an_hourly_claim_with_a_missing_final_punch_out_even_when_a_client_declares_one(): void
    {
        $this->punch('2026-10-16', '09:00', null);
        Sanctum::actingAs($this->employee);

        $this->getJson('/api/v1/attendance/overtime/check?date=2026-10-16&declared_end_time=19%3A00')
            ->assertOk()->assertJsonPath('data.eligible', false)->assertJsonPath('data.code', 'punch_out_missing');
        $this->postJson('/api/v1/attendance/overtime', [
            'date' => '2026-10-16',
            'minutes' => 90,
            'declared_end_time' => '19:00',
            'attachment_tokens' => [$this->clearToken($this->employee)],
        ])->assertStatus(422)->assertJsonValidationErrors(['date']);

        $this->assertSame(0, OvertimeRequest::count());
    }

    // ---- approval ------------------------------------------------------------------------------

    public function test_approval_records_the_minutes_and_can_lower_them_only_with_a_reason(): void
    {
        $this->punch('2026-10-16', '09:00', '19:10');
        $ot = $this->claim('2026-10-16', 90);
        $svc = app(OvertimeService::class);

        $this->assertFalse($svc->approve($ot, $this->manager, null, false, null, null, '', 60)['success'], 'a reason is mandatory');
        $this->assertFalse($svc->approve($ot->fresh(), $this->manager, null, false, null, null, 'more', 120)['success'], 'never more than claimed');
        $this->assertFalse($svc->approve($ot->fresh(), $this->manager, null, false, 'replacement')['success'], 'hourly overtime is paid');

        $res = $svc->approve($ot->fresh(), $this->manager, 'ok', false, null, null, 'Left at 18:30 per the gate log', 60);
        $this->assertTrue($res['success']);
        $ot->refresh();
        $this->assertSame('approved', $ot->status);
        $this->assertSame(60, $ot->approved_minutes);
        $this->assertSame(90, $ot->requested_minutes);
        $this->assertSame('Left at 18:30 per the gate log', $ot->credit_adjust_reason);
        $this->assertSame(0, CompOffLedger::count(), 'hourly overtime never credits replacement leave');
        Notification::assertSentTo($this->employee, TimeCorrectionDecidedNotification::class);
    }

    public function test_legacy_minute_based_rows_are_hourly_claims_that_display_and_stay_approvable(): void
    {
        $legacy = OvertimeRequest::factory()->create(['user_id' => $this->employee->id, 'date' => '2026-08-05', 'requested_minutes' => 480, 'status' => 'pending',
            'approval_chain' => [['level' => 1, 'approver_id' => $this->manager->id, 'status' => 'pending']], 'current_approval_level' => 1]);
        $this->assertSame('legacy_hours', $legacy->fresh()->claim_type, 'the stored data is not rewritten');
        $this->assertSame(['legacy' => true, 'claim_kind' => 'hourly', 'claimed_minutes' => 480, 'payable_minutes' => 480], $legacy->presentationFields());

        Sanctum::actingAs($this->employee);
        $this->getJson('/api/v1/attendance/overtime/mine')->assertOk()->assertJsonPath('data.0.claim_kind', 'hourly')->assertJsonPath('data.0.claimed_minutes', 480);

        $res = app(OvertimeService::class)->approve($legacy->fresh(), $this->manager, null);
        $this->assertTrue($res['success']);
        $this->assertSame('approved', $legacy->fresh()->status);
        $this->assertSame(480, $legacy->fresh()->approved_minutes);
        $this->assertSame('legacy_hours', $legacy->fresh()->claim_type);
        $this->assertSame(8.0, app(OvertimeTotals::class)->forEmployee((string) $this->employee->id, Carbon::parse('2026-08-01'), Carbon::parse('2026-08-31'))['hours']);
    }

    // ---- reporting -----------------------------------------------------------------------------

    public function test_reports_count_approved_hours_and_days_separately_and_day_marks_ignore_hourly_claims(): void
    {
        $this->punch('2026-10-16', '09:00', '19:10');
        $ot = $this->claim('2026-10-16', 90);
        $this->punch('2026-10-15', '09:00', '19:10');
        $this->claim('2026-10-15', 60); // pending: never counted
        app(OvertimeService::class)->approve($ot, $this->manager, null);
        OvertimeRequest::create(['user_id' => $this->employee->id, 'date' => '2026-10-14', 'requested_minutes' => 480, 'status' => 'approved', 'reason' => 'Worked on a rest day',
            'claim_type' => 'rest_day', 'compensation' => 'payment', 'day_credit' => 1.0, 'original_day_credit' => 1.0]);

        $t = app(OvertimeTotals::class)->forEmployee((string) $this->employee->id, Carbon::parse('2026-10-01'), Carbon::parse('2026-10-31'));
        $this->assertSame(90, $t['minutes']);
        $this->assertSame(1.5, $t['hours']);
        $this->assertSame(1.0, $t['days']);
        $this->assertSame(1.0, $t['days_rest_paid']);

        // The register Summary's "OT Hours" column = approved hourly claims; its OT days columns = day claims.
        $row = collect(app(AttendanceReportService::class)->getPerEmployeeMonthlySummary(2026, 10)['rows'])->firstWhere('employee_id', $this->employee->employee_id);
        $this->assertSame(1.5, $row['ot_hours']);
        $this->assertSame(1.0, $row['ot_days_rest']);

        // A working day with an approved hourly claim keeps the plain working-day mark (no green / yellow / red).
        $day = app(AttendanceReportService::class)->getUserAttendanceData($this->employee, 2026, 10, collect(), LeaveSetting::all())['2026-10-16'];
        $this->assertNull($day['marks']['fill']);
        $this->assertNull($day['marks']['font']);
        $this->assertNull($day['overtime']);
    }

    public function test_my_attendance_shows_approved_hours_and_days_on_web_and_mobile(): void
    {
        $this->punch('2026-10-16', '09:00', '19:10');
        app(OvertimeService::class)->approve($this->claim('2026-10-16', 90), $this->manager, null);
        Permission::findOrCreate('attendance.own.view', 'web');
        $this->employee->givePermissionTo('attendance.own.view');
        $this->actingAs($this->employee)->getJson('/attendance/my-monthly-stats?currentMonth=10&currentYear=2026')->assertOk()
            ->assertJsonPath('stats.overtime.minutes', 90)->assertJsonPath('stats.overtime.days', 0);

        Sanctum::actingAs($this->employee);
        $this->getJson('/api/v1/attendance/monthly-summary?month=10&year=2026')->assertOk()
            ->assertJsonPath('data.summary.approved_overtime_minutes', 90)
            ->assertJsonPath('data.summary.approved_overtime_hours', 1.5)
            ->assertJsonPath('data.summary.approved_overtime_days', 0);
    }

    // ---- not claimed yet -----------------------------------------------------------------------

    public function test_the_unclaimed_list_and_the_reminder_include_working_day_overtime(): void
    {
        $this->punch('2026-10-19', '09:00', '19:10');
        $list = app(OvertimeEligibilityService::class)->unclaimed((string) $this->employee->id);
        $row = $list->firstWhere('date', '2026-10-19');
        $this->assertSame('hourly', $row['claim_kind']);
        $this->assertSame(90, $row['eligible_minutes']);

        $this->artisan('overtime:remind-unclaimed', ['--date' => '2026-10-19'])->assertSuccessful();
        Notification::assertSentTo($this->employee, OvertimeUnclaimedReminderNotification::class, function ($n) {
            $data = $n->toArray($this->employee);

            return $n->minutes === 90 && str_contains($data['body'], '1 h 30 min past your shift end');
        });
        $this->assertTrue(DB::table('overtime_claim_reminders')->where('user_id', $this->employee->id)->where('work_date', '2026-10-19')->exists());

        config(['overtime_claims.hourly.remind_unclaimed' => false]);
        DB::table('overtime_claim_reminders')->delete();
        Notification::fake();
        $this->artisan('overtime:remind-unclaimed', ['--date' => '2026-10-19'])->assertSuccessful();
        Notification::assertNothingSent();
    }
}
