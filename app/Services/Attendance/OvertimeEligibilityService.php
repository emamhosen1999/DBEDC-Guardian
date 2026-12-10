<?php

namespace App\Services\Attendance;

use App\Models\HRM\Attendance;
use App\Models\HRM\OvertimeRequest;
use App\Services\Attendance\Contracts\ScheduleResolver;
use App\Services\Attendance\DTO\ShiftSchedule;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Decides whether a day can be claimed as overtime, of which kind, and for how much (owner policy):
 *  - HOURLY (working day, BLA s.108): the minutes worked beyond the rostered shift end (night shifts end the next day), rounded
 *    down to the configured step, capped per day, and claimable from the minimum block;
 *  - DAY (holiday: pay only; rostered rest day: pay or replacement, BLA s.103): credit 1 day when at least half the (usual)
 *    shift was worked, 0.5 day from 2 h, nothing below;
 *  - every claim requires a final recorded punch-out; a declared end time is not evidence of hours worked.
 */
class OvertimeEligibilityService
{
    public const WORKING_DAY = 'working_day';

    public const HOLIDAY = 'holiday';

    public const REST_DAY = 'rest_day';

    public function __construct(
        private readonly ScheduleResolver $schedules,
        private readonly HolidayService $holidays,
    ) {}

    /**
     * @return array{
     *   date: string, day_type: string, eligible: bool, code: ?string, message: ?string,
     *   punched_in: bool, punch_out_missing: bool, worked_minutes: int, shift_minutes: int, credit: float,
     *   compensations: list<string>, first_in: ?string, last_out: ?string, claimed: bool
     * }
     */
    public function evaluate(string $userId, CarbonInterface $date): array
    {
        $date = $date->copy()->startOfDay();
        $schedule = $this->schedules->resolve($userId, $date);
        $holiday = $this->holidays->onDate($date) !== null;
        // OWNER DECISION (2026-10-15): a holiday that falls on the employee's ROSTERED REST DAY is a rest day for claim purposes.
        // Worked: the rest-day rule applies (overtime pay OR replacement leave, the employee chooses). Not worked: the holiday is
        // absorbed by the rest day, so there is no substitute day and nothing is credited (no punch = nothing to claim, no helper
        // entry, no yellow mark). A normal holiday stays "overtime pay only"; a normal rest day "pay or replacement".
        $holidayOnRestDay = $holiday && ! $schedule->isWorkingDay;
        $dayType = $holidayOnRestDay ? self::REST_DAY : ($holiday ? self::HOLIDAY : ($schedule->isWorkingDay ? self::WORKING_DAY : self::REST_DAY));

        $rows = Attendance::query()->where('user_id', $userId)->whereDate('date', $date->toDateString())->whereNotNull('punchin')->orderBy('punchin')->get();
        $punchedIn = $rows->isNotEmpty();
        $closed = $rows->filter(fn ($r) => $r->punchout !== null);
        $punchOutMissing = $punchedIn && $rows->last()?->punchout === null;
        $firstIn = $rows->first()?->punchin;
        $lastOut = $closed->sortByDesc('punchout')->first()?->punchout;

        // Verified minutes: closed punch pairs only.
        $worked = (int) $closed->sum(fn ($r) => max(0, $r->punchin->diffInMinutes($r->punchout)));
        $shift = $this->usualShiftMinutes($userId, $date, $schedule->isWorkingDay ? $schedule->fullDayMinutes : 0);
        $credit = $this->credit($worked, $shift);

        $base = [
            'date' => $date->toDateString(), 'day_type' => $dayType, 'holiday_on_rest_day' => $holidayOnRestDay, 'eligible' => false, 'code' => null, 'message' => null,
            'punched_in' => $punchedIn, 'punch_out_missing' => $punchOutMissing, 'declared' => false,
            'worked_minutes' => $worked, 'shift_minutes' => $shift, 'credit' => 0.0, 'compensations' => [],
            'first_in' => $firstIn?->toIso8601String(), 'last_out' => $lastOut?->toIso8601String(),
            'claimed' => $this->existingClaim($userId, $date, $dayType === self::WORKING_DAY ? 'hourly' : 'day') !== null,
            'claim_kind' => $dayType === self::WORKING_DAY ? 'hourly' : 'day',
            'eligible_minutes' => 0,
        ];

        if ($dayType === self::WORKING_DAY) {
            return $this->evaluateHourly($schedule, $rows, $base);
        }
        if (! $punchedIn) {
            return ['code' => 'no_punch', 'message' => __('overtime.refused.no_punch')] + $base;
        }
        if ($base['claimed']) {
            return ['code' => 'already_claimed', 'message' => __('overtime.refused.already_claimed')] + $base;
        }
        if ($punchOutMissing) {
            return ['code' => 'punch_out_missing', 'message' => __('overtime.refused.punch_out_required')] + $base;
        }

        // Compensation choices for this kind of day.
        $compensations = $dayType === self::HOLIDAY ? ['payment'] : ['payment', 'replacement'];

        if ($credit <= 0) {
            return ['code' => 'under_minimum', 'message' => __('overtime.refused.under_minimum', ['hours' => round(config('overtime_claims.min_minutes') / 60, 1)])] + $base;
        }

        return ['eligible' => true, 'credit' => $credit, 'compensations' => $compensations] + $base;
    }

    /**
     * A working day: the minutes worked beyond the rostered shift end are the claimable overtime (paid by the hour).
     *
     * @param  Collection<int, Attendance>  $rows  the day's punches, first punch-in first
     */
    private function evaluateHourly(ShiftSchedule $schedule, Collection $rows, array $base): array
    {
        $cfg = $this->hourlyRules();
        $shiftEnd = $schedule->end->copy();
        $closed = $rows->filter(fn ($r) => $r->punchout !== null);
        $punchOutMissing = $rows->isNotEmpty() && $rows->last()?->punchout === null;

        // Verified minutes beyond the shift end: the part of each closed punch pair that lies after it.
        $beyond = (int) $closed->sum(fn ($r) => $this->minutesAfter($r->punchin, $r->punchout, $shiftEnd));
        $worked = $base['worked_minutes'];
        $eligible = $punchOutMissing ? 0 : $this->eligibleMinutes($beyond);

        $base = [
            'claim_kind' => 'hourly', 'declared' => false, 'compensations' => ['payment'], 'worked_minutes' => $worked,
            'beyond_minutes' => $beyond, 'eligible_minutes' => $eligible, 'credit' => 0.0,
            'shift_start' => $schedule->start->toIso8601String(), 'shift_end' => $shiftEnd->toIso8601String(),
            'crosses_midnight' => (bool) $schedule->crossesMidnight,
            'rules' => $cfg,
        ] + $base;

        if ($rows->isEmpty()) {
            return ['code' => 'no_punch', 'message' => __('overtime.refused.no_punch')] + $base;
        }
        if ($base['claimed']) {
            return ['code' => 'already_claimed', 'message' => __('overtime.refused.already_claimed')] + $base;
        }
        if ($punchOutMissing) {
            return ['code' => 'punch_out_missing', 'message' => __('overtime.refused.punch_out_required'), 'eligible_minutes' => 0] + $base;
        }
        if ($eligible < $cfg['min_block_minutes']) {
            return ['code' => 'under_minimum_hourly', 'message' => __('overtime.refused.under_minimum_hourly', ['minutes' => $cfg['min_block_minutes'], 'end' => $shiftEnd->format('H:i')])] + $base;
        }

        return ['eligible' => true] + $base;
    }

    /** The hourly rules in force (config), as the clients show them. */
    public function hourlyRules(): array
    {
        return [
            'min_block_minutes' => max(1, (int) config('overtime_claims.hourly.min_block_minutes', 30)),
            'rounding_minutes' => max(1, (int) config('overtime_claims.hourly.rounding_minutes', 15)),
            'daily_cap_minutes' => max(0, (int) config('overtime_claims.hourly.daily_cap_minutes', 120)),
            'document_required' => (bool) config('overtime_claims.hourly.document_required', true),
        ];
    }

    /** Raw minutes beyond the shift end -> claimable minutes: rounded down to the step, capped per day, 0 below the minimum block. */
    public function eligibleMinutes(int $beyondMinutes): int
    {
        $cfg = $this->hourlyRules();
        $rounded = intdiv(max(0, $beyondMinutes), $cfg['rounding_minutes']) * $cfg['rounding_minutes'];
        $capped = $cfg['daily_cap_minutes'] > 0 ? min($rounded, $cfg['daily_cap_minutes']) : $rounded;

        return $capped >= $cfg['min_block_minutes'] ? $capped : 0;
    }

    /** Minutes of [in, out] that lie after $after. */
    private function minutesAfter(CarbonInterface $in, CarbonInterface $out, CarbonInterface $after): int
    {
        $from = $in->greaterThan($after) ? $in : $after;

        return $out->greaterThan($from) ? (int) $from->diffInMinutes($out) : 0;
    }

    /** 1 day from half the shift, 0.5 day from the minimum (2 h), otherwise nothing. */
    public function credit(int $workedMinutes, int $shiftMinutes): float
    {
        $min = (int) config('overtime_claims.min_minutes');
        if ($workedMinutes < $min) {
            return 0.0;
        }
        $fullAt = max($min, (int) ceil($shiftMinutes * (float) config('overtime_claims.full_day_fraction')));

        return $workedMinutes >= $fullAt ? 1.0 : 0.5;
    }

    /**
     * The employee's usual shift length: the rostered shift of that day, or (rest day / holiday without a shift) the
     * length of the shift on their next working day from the roster pattern.
     */
    public function usualShiftMinutes(string $userId, CarbonInterface $date, int $rostered = 0): int
    {
        if ($rostered > 0) {
            return $rostered;
        }
        for ($i = 1; $i <= 14; $i++) {
            $s = $this->schedules->resolve($userId, $date->copy()->addDays($i));
            if ($s->isWorkingDay && $s->fullDayMinutes > 0) {
                return $s->fullDayMinutes;
            }
        }

        return 480;
    }

    /**
     * The live claim of that kind on that date. Hourly: a working-day claim or a legacy minute-based request (the same paid
     * hours); day: a holiday or rest-day claim. Rejected and cancelled claims do not count.
     */
    public function existingClaim(string $userId, CarbonInterface $date, string $kind = 'day'): ?OvertimeRequest
    {
        return OvertimeRequest::query()->where('user_id', $userId)->whereDate('date', $date->toDateString())
            ->whereIn('claim_type', $kind === 'hourly' ? OvertimeRequest::HOURLY_TYPES : OvertimeRequest::DAY_TYPES)
            ->whereNotIn('status', ['rejected', 'cancelled'])->first();
    }

    /**
     * Overtime in the claim window that has not been claimed (the "Overtime worked, not claimed" list): rest-day and holiday work
     * (day claims) and working days with time beyond the shift end (hourly claims).
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function unclaimed(string $userId, ?CarbonInterface $today = null): Collection
    {
        $today = ($today ?? Carbon::today())->copy()->startOfDay();
        $from = $today->copy()->subDays((int) config('overtime_claims.claim_window_days'));

        $dates = Attendance::query()->where('user_id', $userId)->whereBetween('date', [$from->toDateString(), $today->toDateString()])
            ->whereNotNull('punchin')->pluck('date')->map(fn ($d) => Carbon::parse($d)->toDateString())->unique()->sortDesc()->values();

        return $dates->map(fn ($d) => $this->evaluate($userId, Carbon::parse($d)))
            ->filter(fn ($r) => $r['eligible'] && ! $r['claimed'])
            ->values();
    }
}
