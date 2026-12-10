<?php

namespace App\Services\Attendance;

use App\Models\HRM\Attendance;
use App\Models\HRM\AttendanceSetting;
use App\Models\HRM\CompOffLedger;
use App\Models\HRM\Department;
use App\Models\HRM\LeaveSetting;
use App\Models\HRM\OvertimeRequest;
use App\Models\HRM\ReplacementLeaveRequest;
use App\Models\User;
use App\Services\Attendance\Contracts\PolicyResolver;
use App\Services\Attendance\Contracts\ScheduleResolver;
use App\Services\Attendance\DTO\DayAttendance;
use App\Services\Attendance\DTO\ShiftSchedule;
use App\Services\Leave\LeaveDayCalculator;
use App\Support\Attendance\AttendanceSymbol;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Service for attendance report aggregation, stats calculation,
 * monthly report generation, and leave count calculations.
 */
class AttendanceReportService
{
    /**
     * Get all Employee users with their attendances and leaves for a given month.
     */
    public function getEmployeeUsersWithAttendanceAndLeaves(int $year, int $month, ?int $departmentId = null, ?string $userId = null, ?int $designationId = null, ?string $employee = null, ?array $employeeIds = null): Collection
    {
        $query = User::query()
            ->select('users.*')
            ->leftJoin('designations', 'users.designation_id', '=', 'designations.id');

        if ($userId !== null) {
            $query->where('users.employee_id', (string) $userId);
        } else {
            $query->role('Employee');

            // Actor scope (DepartmentScope::visibleEmployeeIds): null = unrestricted,
            // an empty list must yield nobody, never everybody.
            if ($employeeIds !== null) {
                $query->whereIn('users.employee_id', $employeeIds === [] ? ['__NONE__'] : $employeeIds);
            }

            if ($departmentId) {
                $query->where('users.department_id', $departmentId);
            }

            if ($designationId) {
                $query->where('users.designation_id', $designationId);
            }

            if (! empty($employee)) {
                $query->where(function ($q) use ($employee) {
                    $q->where('users.name', 'like', '%'.$employee.'%')
                        ->orWhere('users.employee_id', 'like', '%'.$employee.'%');
                });
            }
        }

        return $query->orderByRaw('COALESCE(designations.hierarchy_level, 999) ASC')
            ->orderBy('users.name')
            ->with([
                'offboarding',
                'department',
                'designation',
                'attendances' => function ($query) use ($year, $month) {
                    $query->whereYear('date', $year)
                        ->whereMonth('date', $month)
                        ->where('policy_status', '!=', 'rejected');
                },
                'leaves' => function ($query) use ($year, $month) {
                    $query->join('leave_settings', 'leaves.leave_type', '=', 'leave_settings.id')
                        ->select('leaves.*', 'leave_settings.type as leave_type')
                        // Only APPROVED leaves mark a day as on-leave; pending/rejected leaves must
                        // not mask an absence in the grid (stats already count approved-only).
                        ->where('leaves.status', 'approved')
                        ->where(function ($query) use ($year, $month) {
                            $query->whereYear('leaves.from_date', $year)
                                ->whereMonth('leaves.from_date', $month)
                                ->orWhereYear('leaves.to_date', $year)
                                ->whereMonth('leaves.to_date', $month);
                        })
                        ->orderBy('leaves.from_date', 'desc');
                },
            ])->get();
    }

    /**
     * Get holidays for a given month.
     */
    public function getHolidaysForMonth(int $year, int $month): Collection
    {
        $start = Carbon::create($year, $month, 1)->startOfDay();
        $end = $start->copy()->endOfMonth()->endOfDay();

        return app(HolidayService::class)->forRange($start, $end);
    }

    /**
     * Get leave counts grouped by user and type for a given month.
     */
    public function getLeaveCountsArray(int $year, int $month): array
    {
        $monthStart = Carbon::create($year, $month, 1)->startOfDay();
        $monthEnd = $monthStart->copy()->endOfMonth()->endOfDay();

        $leaveCounts = DB::table('leaves')
            ->join('leave_settings', 'leaves.leave_type', '=', 'leave_settings.id')
            ->select(
                'leaves.user_id',
                'leave_settings.type as leave_type',
                'leaves.from_date',
                'leaves.to_date',
                'leaves.no_of_days',
                'leaves.is_half_day'
            )
            // Approved-only, matching the engine/grid so the leave-type tallies reconcile.
            ->whereRaw('LOWER(leaves.status) = ?', ['approved'])
            ->whereDate('leaves.from_date', '<=', $monthEnd->toDateString())
            ->whereDate('leaves.to_date', '>=', $monthStart->toDateString())
            ->get();

        $leaveCountsArray = [];
        $dayCalculator = app(LeaveDayCalculator::class);

        foreach ($leaveCounts as $leave) {
            $userId = $leave->user_id;
            $leaveType = $leave->leave_type;
            $leaveStart = Carbon::parse($leave->from_date)->startOfDay()->max($monthStart);
            $leaveEnd = Carbon::parse($leave->to_date)->startOfDay()->min($monthEnd);
            $daysByMonth = $dayCalculator->computeByMonth(
                (string) $userId,
                $leaveStart,
                $leaveEnd,
                (bool) $leave->is_half_day || (float) $leave->no_of_days === 0.5
            );
            $totalDays = $daysByMonth[$month] ?? 0.0;

            if (! isset($leaveCountsArray[$userId])) {
                $leaveCountsArray[$userId] = [
                    'Casual' => 0,
                    'Sick' => 0,
                    'Weekend' => 0,
                    'Earned' => 0,
                ];
            }
            $leaveCountsArray[$userId][$leaveType] = $totalDays;
        }

        return $leaveCountsArray;
    }

    /**
     * Compile per-user attendance data for a given month (day-by-day status).
     */
    public function getUserAttendanceData($user, int $year, int $month, $holidays, $leaveTypes, ?Collection $overtime = null): array
    {
        $attendanceData = [
            'user_id' => $user->id,
            'employee_id' => $user->employee_id,
            'name' => $user->name,
            'profile_image_url' => $user->profile_image_url,
        ];

        $resolver = app(ScheduleResolver::class);
        $policyResolver = app(PolicyResolver::class);
        $statusEngine = app(AttendanceStatusService::class);

        $dayResults = $this->buildMonthlyDayResults(
            $user, $year, $month, $holidays, null, $resolver, $policyResolver, $statusEngine
        );

        // Overtime applications of the month, by date (preloaded in bulk by the register; otherwise read here).
        $overtime ??= OvertimeRequest::query()->where('user_id', $user->id)
            ->whereBetween('date', [Carbon::create($year, $month, 1)->toDateString(), Carbon::create($year, $month, 1)->endOfMonth()->toDateString()])
            ->get();
        $otByDate = $overtime->groupBy(fn ($r) => Carbon::parse($r->date)->toDateString());

        foreach ($dayResults as $dateString => $ctx) {
            /** @var DayAttendance $result */
            $result = $ctx['result'];
            $attendancesForDate = $ctx['attendances'];
            $date = Carbon::parse($dateString);
            $worked = $result->worked_minutes;

            $effective = $this->classifyDay($ctx);

            $isWorkedDay = in_array($effective, [
                DayAttendance::PRESENT, DayAttendance::LATE, DayAttendance::HALF_DAY, DayAttendance::SHORT,
            ], true);

            $punchIn = null;
            $punchOut = null;
            $totalWorkHours = '00:00';

            if ($isWorkedDay && $attendancesForDate->isNotEmpty()) {
                $first = $attendancesForDate->first();
                $last = $attendancesForDate->count() === 1
                    ? $first
                    : $attendancesForDate->reverse()->first(fn ($item) => $item->punchout !== null);
                $punchIn = $first->punchin;
                $punchOut = $last ? $last->punchout : null;
                $totalWorkHours = sprintf('%02d:%02d', intdiv($worked, 60), $worked % 60);
            }

            [$symbol, $remarks] = $this->mapStatusToDisplay(
                $effective, $ctx['holiday'], $ctx['leave'], $leaveTypes, $date, $worked
            );

            // Hard rule: at least one punch-in that day = Present, regardless of a
            // missing punch-out or any classification edge. A person who stood at
            // the machine is never displayed as Absent.
            $hasPunchIn = $attendancesForDate->contains(fn ($a) => $a->punchin !== null);
            if ($hasPunchIn && $symbol === AttendanceSymbol::ABSENT) {
                [$symbol, $remarks] = [AttendanceSymbol::PRESENT, $result->is_complete ? 'Present' : 'Present (no punch-out)'];
                $effective = DayAttendance::PRESENT;
            }

            // Days before the person joined or after their last working day are not attendance at all.
            if ($ctx['before_join'] || $ctx['after_termination']) {
                if (! $hasPunchIn) {
                    [$symbol, $remarks] = [AttendanceSymbol::NOT_YET, $ctx['before_join'] ? 'Before joining' : 'After last working day'];
                    $effective = 'not_employed';
                }
            }

            // A rostered day is only ABSENT once it can no longer be worked. Future
            // days — and today's shift while its window is still open — are
            // "scheduled", not absences.
            if ($effective === DayAttendance::ABSENT) {
                $isFuture = $date->copy()->startOfDay()->greaterThan(now()->startOfDay());
                $stillOpen = $date->isToday()
                    && $ctx['schedule']->isWorkingDay
                    && $ctx['schedule']->end->isFuture();
                if ($isFuture || $stillOpen) {
                    [$symbol, $remarks] = [AttendanceSymbol::NOT_YET, $isFuture ? 'Scheduled' : 'Shift not started'];
                    $effective = 'scheduled';
                }
            }

            // Overtime / rest-day / festival marks, from the rostered schedule (never the weekday).
            $worked_day = $symbol === AttendanceSymbol::PRESENT;
            $restDay = ! $ctx['schedule']->isWorkingDay && ! $ctx['holiday'];
            // A holiday on the rostered rest day keeps the festival colouring AND gets the rest-day border (owner decision).
            $restDayWork = $worked_day && ! $ctx['schedule']->isWorkingDay;
            // Day marks follow DAY claims only: an hourly claim (working-day overtime) never changes a mark (owner rule).
            $otApps = $otByDate->get($dateString, collect())->reject(fn ($r) => $r->claim_type === OvertimeRequest::WORKING_DAY)
                ->map(fn ($r) => AttendanceSymbol::otState($r->status))->filter()->unique();
            $otState = $otApps->contains(AttendanceSymbol::OT_APPROVED) ? AttendanceSymbol::OT_APPROVED
                : ($otApps->contains(AttendanceSymbol::OT_PENDING) ? AttendanceSymbol::OT_PENDING
                : ($otApps->contains(AttendanceSymbol::OT_DECLINED) ? AttendanceSymbol::OT_DECLINED : null));
            // Overtime is not hourly: only rest-day and holiday work can carry an overtime mark (never extra hours on a working day).
            // A rest day or holiday punched in but never out can still be claimed (on a declared end time), so it stays
            // yellow until claimed whatever the (unverified) minutes say.
            $openRestDay = ($restDayWork || ($worked_day && $ctx['holiday'])) && $hasPunchIn && ! $attendancesForDate->contains(fn ($a) => $a->punchout !== null);
            $marks = AttendanceSymbol::marks($symbol, (bool) $ctx['holiday'], $restDayWork, $otState, $result->worked_minutes >= AttendanceSymbol::MIN_CLAIM_MINUTES || $openRestDay);

            $attendanceData[$dateString] = [
                'status' => $symbol,
                'symbol' => $symbol,
                'is_festival' => (bool) $ctx['holiday'],
                'is_rest_day' => $restDay,
                'overtime' => $otState,
                'marks' => $marks,
                'status_code' => $effective,
                'is_complete' => $result->is_complete,
                'punch_in' => $punchIn,
                'punch_out' => $punchOut,
                'total_work_hours' => $totalWorkHours,
                'remarks' => $remarks,
                'ot_minutes' => $result->ot_minutes,
                'worked_minutes' => $result->worked_minutes,
                'double_time_minutes' => $result->double_time_minutes,
                'regular_minutes' => $result->regular_minutes,
                'break_deducted_minutes' => $result->break_deducted_minutes,
                'policy_events' => $result->policy_events,
            ];
        }

        return $attendanceData;
    }

    /**
     * Build a flat one-row-per-employee-per-day attendance log across an arbitrary
     * date range. Reuses the month-keyed engine per month and trims to [from, to].
     * Both the on-screen log endpoint and the range export consume this method.
     *
     * @param  array<string,mixed>  $filters  department_id, designation_id, employee, status, user_id
     * @return array<int,array<string,mixed>>
     */
    public function getRangedAttendanceLog(Carbon $from, Carbon $to, array $filters = []): array
    {
        $from = $from->copy()->startOfDay();
        $to = $to->copy()->startOfDay();

        $departmentId = $filters['department_id'] ?? null;
        $designationId = $filters['designation_id'] ?? null;
        $employee = $filters['employee'] ?? null;
        $statusFilter = $filters['status'] ?? null;
        $userId = $filters['user_id'] ?? null;
        $employeeIds = $filters['team_member_ids'] ?? null;

        $leaveTypes = LeaveSetting::all();

        $rows = [];
        $cursor = $from->copy()->startOfMonth();
        while ($cursor->lte($to)) {
            $year = (int) $cursor->year;
            $month = (int) $cursor->month;

            $users = $this->getEmployeeUsersWithAttendanceAndLeaves(
                $year, $month, $departmentId, $userId, $designationId, $employee, $employeeIds
            );
            $holidays = $this->getHolidaysForMonth($year, $month);

            foreach ($users as $user) {
                $data = $this->getUserAttendanceData($user, $year, $month, $holidays, $leaveTypes);

                foreach ($data as $dateString => $day) {
                    if (! is_array($day) || ! isset($day['status_code'])) {
                        continue; // skip meta keys (user_id, employee_id, name, profile_image_url)
                    }

                    $date = Carbon::parse($dateString)->startOfDay();
                    if ($date->lt($from) || $date->gt($to)) {
                        continue;
                    }

                    $rows[] = [
                        'date' => $dateString,
                        'user_id' => $user->id,
                        'employee_id' => $user->employee_id,
                        'employee_name' => $user->name,
                        'department' => $user->department->name ?? null,
                        'designation' => $user->designation->title ?? null,
                        'clock_in' => $day['punch_in'],
                        'clock_out' => $day['punch_out'],
                        'work_hours' => $day['total_work_hours'],
                        'worked_minutes' => $day['worked_minutes'] ?? 0,
                        'status' => $day['status'],
                        'symbol' => $day['symbol'],
                        'status_label' => AttendanceSymbol::label($day['symbol']),
                        'status_code' => $day['status_code'],
                        'is_complete' => $day['is_complete'],
                        'remarks' => $day['remarks'],
                    ];
                }
            }

            $cursor->addMonth();
        }

        usort($rows, fn ($a, $b) => [$a['date'], $a['employee_name']] <=> [$b['date'], $b['employee_name']]);

        if (! empty($statusFilter)) {
            $rows = array_values(array_filter($rows, fn ($r) => $this->matchesStatusFilter($r, $statusFilter)));
        }

        return $rows;
    }

    /**
     * Match a materialized log row against a derived-status filter keyword.
     */
    private function matchesStatusFilter(array $row, string $filter): bool
    {
        $worked = [DayAttendance::PRESENT, DayAttendance::LATE, DayAttendance::HALF_DAY, DayAttendance::SHORT];

        return match ($filter) {
            'present' => in_array($row['status_code'], $worked, true),
            'absent' => $row['status_code'] === DayAttendance::ABSENT,
            'on_leave' => $row['status_code'] === DayAttendance::ON_LEAVE,
            'holiday' => $row['status_code'] === DayAttendance::HOLIDAY,
            'day_off' => in_array($row['status_code'], [DayAttendance::WEEKEND, DayAttendance::DAY_OFF], true),
            'incomplete' => in_array($row['status_code'], $worked, true) && $row['is_complete'] === false,
            default => true,
        };
    }

    /**
     * Calculate monthly attendance statistics (present/absent/late/hours/etc.).
     *
     * Returns an associative array suitable for a JSON response.
     */
    public function calculateMonthlyStats(
        int $currentMonth,
        int $currentYear,
        bool $isGlobalScope,
        ?string $userId,
        bool $withBreakdown = false,
        ?int $departmentId = null,
        ?array $employeeIds = null
    ): array {
        $resolver = app(ScheduleResolver::class);
        $policyResolver = app(PolicyResolver::class);
        $statusEngine = app(AttendanceStatusService::class);

        $settings = AttendanceSetting::first();
        $weekendDays = $settings->weekend_days ?? ['saturday', 'sunday'];

        $startOfMonth = Carbon::create($currentYear, $currentMonth, 1)->startOfDay();
        $endOfMonth = $startOfMonth->copy()->endOfMonth()->endOfDay();
        $analysisEndDate = $endOfMonth->isFuture() ? Carbon::now()->endOfDay() : $endOfMonth;

        // Calendar-level meta (describes the month, not per-employee man-days).
        $totalDaysInMonth = $startOfMonth->daysInMonth;
        $holidaysCount = $this->getTotalHolidayDays($currentYear, $currentMonth);
        $weekendCount = $this->getWeekendDaysCount($currentYear, $currentMonth, $weekendDays);
        $calendarWorkingDays = max(0, $totalDaysInMonth - $holidaysCount - $weekendCount);

        $holidays = $this->getHolidaysForMonth($currentYear, $currentMonth);

        $users = $this->getEmployeeUsersWithAttendanceAndLeaves(
            $currentYear, $currentMonth, $isGlobalScope ? $departmentId : null, $isGlobalScope ? null : $userId,
            null, null, $isGlobalScope ? $employeeIds : null
        );

        $totalEmployees = $users->count();

        // Breakdown accumulators — filled in the same engine pass as the totals
        // below, so the analytics can never disagree with the headline figures.
        $daily = [];
        $departments = [];
        $weekday = [];
        $lateBuckets = ['1–15 min' => 0, '16–30 min' => 0, '31–60 min' => 0, '60+ min' => 0];
        $lateMinutesTotal = 0;
        $scheduledPresentTotal = 0;
        $people = [];
        if ($withBreakdown) {
            $users->loadMissing('department:id,name');
            foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $label) {
                $weekday[$label] = ['day' => $label, 'expected' => 0, 'present' => 0, 'scheduled_present' => 0, 'late' => 0, 'absent' => 0];
            }
        }

        $present = 0;
        $absent = 0;
        $leaveDays = 0;
        $lateArrivals = 0;
        $workMinutes = 0;
        $otMinutes = 0;
        $potentialManDays = 0;
        $perfectCount = 0;

        $workedStatuses = [
            DayAttendance::PRESENT, DayAttendance::LATE, DayAttendance::HALF_DAY, DayAttendance::SHORT,
        ];

        foreach ($users as $user) {
            $dayResults = $this->buildMonthlyDayResults(
                $user, $currentYear, $currentMonth, $holidays, $analysisEndDate,
                $resolver, $policyResolver, $statusEngine
            );

            $userPresent = 0;
            $userWorkingDays = 0;
            $userLate = 0;
            $userLateMinutes = 0;
            $userScheduledPresent = 0;
            $userAbsent = 0;
            $userLeave = 0;

            foreach ($dayResults as $dateKey => $ctx) {
                if ($ctx['before_join'] || $ctx['after_termination']) {
                    continue;
                }

                /** @var DayAttendance $result */
                $result = $ctx['result'];
                $effective = $this->classifyDay($ctx);
                $lf = $result->leave_fraction; // 0 / 0.5 / 1.0

                $before = [$present, $absent, $leaveDays, $lateArrivals, $potentialManDays];

                if ($lf > 0) {
                    $leaveDays += $lf;
                }

                if (in_array($effective, $workedStatuses, true)) {
                    // A present day may also carry a 0.5 leave (half-day worked the other half).
                    $present += (1.0 - $lf);
                    $userPresent += (1.0 - $lf);
                    // Hours/late only accrue on worked-effective days (a punch on a leave
                    // day is effective ON_LEAVE and contributes nothing, matching the grid).
                    $workMinutes += $result->worked_minutes;
                    $otMinutes += $result->ot_minutes;
                    if ($result->late_minutes > 0) {
                        $lateArrivals++;
                    }
                } elseif ($effective === DayAttendance::ABSENT) {
                    $absent++;
                } elseif ($effective === DayAttendance::ON_LEAVE) {
                    // Half-day leave with no punch: the worked half is a no-show.
                    if (in_array('half_day_leave_unworked', $result->flags, true)) {
                        $absent += (1.0 - $lf);
                    }
                }

                // The scheduled working portion not excused by leave (excludes off-days,
                // holidays, and the leave fraction — leave does not reduce attendance %).
                if ($ctx['schedule']->isWorkingDay && ! $ctx['holiday']) {
                    $userWorkingDays += (1.0 - $lf);
                    $potentialManDays += (1.0 - $lf);
                }

                if ($withBreakdown) {
                    $dPresent = $present - $before[0];
                    $dAbsent = $absent - $before[1];
                    $dLeave = $leaveDays - $before[2];
                    $dLate = $lateArrivals - $before[3];
                    $dExpected = $potentialManDays - $before[4];
                    $dScheduledPresent = min($dPresent, $dExpected);
                    $scheduledPresentTotal += $dScheduledPresent;
                    $userScheduledPresent += $dScheduledPresent;

                    if (! isset($daily[$dateKey])) {
                        $daily[$dateKey] = ['date' => $dateKey, 'expected' => 0, 'present' => 0, 'scheduled_present' => 0, 'on_time' => 0, 'late' => 0, 'absent' => 0, 'leave' => 0];
                    }
                    $daily[$dateKey]['scheduled_present'] += $dScheduledPresent;
                    $daily[$dateKey]['expected'] += $dExpected;
                    $daily[$dateKey]['present'] += $dPresent;
                    $daily[$dateKey]['late'] += $dLate;
                    $daily[$dateKey]['on_time'] += max(0, $dPresent - $dLate);
                    $daily[$dateKey]['absent'] += $dAbsent;
                    $daily[$dateKey]['leave'] += $dLeave;

                    $dow = Carbon::parse($dateKey)->format('D');
                    $weekday[$dow]['expected'] += $dExpected;
                    $weekday[$dow]['present'] += $dPresent;
                    $weekday[$dow]['scheduled_present'] += $dScheduledPresent;
                    $weekday[$dow]['late'] += $dLate;
                    $weekday[$dow]['absent'] += $dAbsent;

                    if ($dLate > 0) {
                        $minutes = (int) $result->late_minutes;
                        $lateMinutesTotal += $minutes;
                        $userLateMinutes += $minutes;
                        $lateBuckets[match (true) {
                            $minutes <= 15 => '1–15 min',
                            $minutes <= 30 => '16–30 min',
                            $minutes <= 60 => '31–60 min',
                            default => '60+ min',
                        }]++;
                    }

                    $userLate += $dLate;
                    $userAbsent += $dAbsent;
                    $userLeave += $dLeave;
                }
            }

            if ($withBreakdown) {
                $deptName = $user->department?->name ?? 'Unassigned';
                $departments[$deptName] ??= ['department' => $deptName, 'employees' => 0, 'expected' => 0, 'present' => 0, 'scheduled_present' => 0, 'late' => 0, 'absent' => 0, 'leave' => 0];
                $departments[$deptName]['employees']++;
                $departments[$deptName]['scheduled_present'] += $userScheduledPresent;
                $departments[$deptName]['expected'] += $userWorkingDays;
                $departments[$deptName]['present'] += $userPresent;
                $departments[$deptName]['late'] += $userLate;
                $departments[$deptName]['absent'] += $userAbsent;
                $departments[$deptName]['leave'] += $userLeave;

                $people[] = [
                    'employee_id' => (string) $user->employee_id,
                    'name' => $user->name,
                    'department' => $deptName,
                    'expected' => $userWorkingDays,
                    'present' => $userPresent,
                    'late' => $userLate,
                    'late_minutes' => $userLateMinutes,
                    'absent' => $userAbsent,
                    'leave' => $userLeave,
                    'rate' => $userWorkingDays > 0 ? round($userScheduledPresent / $userWorkingDays * 100, 1) : null,
                ];
            }

            if ($userWorkingDays > 0 && $userPresent >= $userWorkingDays) {
                $perfectCount++;
            }
        }

        $attendancePercentage = $potentialManDays > 0
            ? round(($present / $potentialManDays) * 100, 1)
            : 0;

        $averageWorkHours = $present > 0
            ? round(($workMinutes / 60) / $present, 1)
            : 0;

        return [
            'meta' => [
                'month' => $startOfMonth->format('F Y'),
                'scope' => $isGlobalScope ? 'Global' : 'Single',
                'totalEmployees' => (int) $totalEmployees,
                'workingDays' => (int) $calendarWorkingDays,
                'holidays' => (int) $holidaysCount,
                'weekends' => (int) $weekendCount,
            ],
            'attendance' => [
                'present' => $this->numify($present),
                'absent' => $this->numify($absent),
                'leaves' => $this->numify($leaveDays),
                'lateArrivals' => (int) $lateArrivals,
                'percentage' => $attendancePercentage,
                'perfectCount' => (int) $perfectCount,
            ],
            'hours' => [
                'totalWork' => round($workMinutes / 60, 1),
                'averageDaily' => $averageWorkHours,
                'overtime' => round($otMinutes / 60, 1),
            ],
        ] + ($withBreakdown ? ['breakdown' => $this->shapeBreakdown(
            $daily, $departments, $weekday, $lateBuckets, $lateMinutesTotal, $lateArrivals, $people, $isGlobalScope,
            $scheduledPresentTotal, $potentialManDays, $present
        )] : []);
    }

    /**
     * Turn the breakdown accumulators into chart-ready series.
     * Rates are present ÷ expected working man-days; leave is excluded from
     * "expected", matching the headline attendance percentage.
     */
    private function shapeBreakdown(
        array $daily, array $departments, array $weekday, array $lateBuckets,
        int $lateMinutesTotal, int $lateArrivals, array $people, bool $isGlobalScope,
        float|int $scheduledPresent, float|int $expected, float|int $present
    ): array {
        // Rates use present-on-scheduled-days only, so they are bounded by 100%.
        $rate = fn ($scheduled, $expected) => $expected > 0 ? round($scheduled / $expected * 100, 1) : null;
        $num = fn ($v) => $this->numify($v);

        ksort($daily);
        $dailySeries = array_values(array_map(fn ($d) => [
            'date' => $d['date'],
            'label' => Carbon::parse($d['date'])->format('j M'),
            'weekday' => Carbon::parse($d['date'])->format('D'),
            'expected' => $num($d['expected']),
            'on_time' => $num($d['on_time']),
            'late' => $num($d['late']),
            'absent' => $num($d['absent']),
            'leave' => $num($d['leave']),
            'rate' => $rate($d['scheduled_present'], $d['expected']),
        ], $daily));

        $deptSeries = collect($departments)
            ->map(fn ($d) => [
                'department' => $d['department'],
                'employees' => $d['employees'],
                'present' => $num($d['present']),
                'late' => $d['late'],
                'absent' => $num($d['absent']),
                'leave' => $num($d['leave']),
                'rate' => $rate($d['scheduled_present'], $d['expected']),
                'late_rate' => $d['present'] > 0 ? round($d['late'] / $d['present'] * 100, 1) : null,
            ])
            ->sortBy(fn ($d) => $d['rate'] ?? 101)
            ->values()
            ->all();

        $weekdaySeries = array_values(array_map(fn ($w) => [
            'day' => $w['day'],
            'expected' => $num($w['expected']),
            'late' => $w['late'],
            'absent' => $num($w['absent']),
            'rate' => $rate($w['scheduled_present'], $w['expected']),
        ], $weekday));

        $peopleCol = collect($people)->filter(fn ($p) => $p['expected'] > 0);

        return [
            'rate' => [
                'scheduled' => $rate($scheduledPresent, $expected),
                'expected_days' => $num($expected),
                'present_on_schedule' => $num($scheduledPresent),
                // Days worked that were not scheduled (weekends, days off).
                'off_schedule_days' => $num(max(0, $present - $scheduledPresent)),
            ],
            'daily' => $dailySeries,
            'departments' => $isGlobalScope ? $deptSeries : [],
            'weekday' => $weekdaySeries,
            'punctuality' => [
                'buckets' => collect($lateBuckets)->map(fn ($count, $label) => ['bucket' => $label, 'count' => $count])->values()->all(),
                'average_late_minutes' => $lateArrivals > 0 ? round($lateMinutesTotal / $lateArrivals, 1) : 0,
                'total_late_minutes' => $lateMinutesTotal,
            ],
            // Named lists are only meaningful — and only appropriate — for a team view.
            'watchlist' => $isGlobalScope ? [
                'most_late' => $peopleCol->filter(fn ($p) => $p['late'] > 0)->sortByDesc('late')->take(5)->values()->all(),
                'most_absent' => $peopleCol->filter(fn ($p) => $p['absent'] > 0)->sortByDesc('absent')->take(5)->values()->all(),
                'lowest_rate' => $peopleCol->sortBy('rate')->take(5)->values()->all(),
            ] : null,
        ];
    }

    /**
     * Per-employee monthly totals for the accounts handoff.
     *
     * Reuses the SAME engine pass as the grid/dashboard (buildMonthlyDayResults + classifyDay)
     * so the sheet cannot diverge from what the admin sees. Leave-days are engine-derived
     * (already exclude weekends/holidays via precedence). Whole-day model until B3.
     *
     * @return array{meta: array, rows: array<int, array>}
     */
    public function getPerEmployeeMonthlySummary(int $year, int $month, ?int $departmentId = null, ?array $employeeIds = null, ?CarbonInterface $rangeFrom = null, ?CarbonInterface $rangeTo = null): array
    {
        $resolver = app(ScheduleResolver::class);
        $policyResolver = app(PolicyResolver::class);
        $statusEngine = app(AttendanceStatusService::class);

        $startOfMonth = Carbon::create($year, $month, 1)->startOfDay();
        $endOfMonth = $startOfMonth->copy()->endOfMonth()->endOfDay();
        $analysisEndDate = $endOfMonth->isFuture() ? Carbon::now()->endOfDay() : $endOfMonth;

        $holidays = $this->getHolidaysForMonth($year, $month);
        $users = $this->getEmployeeUsersWithAttendanceAndLeaves($year, $month, $departmentId, null, null, null, $employeeIds);

        // Paid/unpaid lookup. The leaves eager-load aliases leave_type to the type
        // NAME, so resolve by name; fall back to id for any numeric leave_type.
        $paidById = LeaveSetting::query()->pluck('is_paid', 'id');
        $paidByName = LeaveSetting::query()->pluck('is_paid', 'type');

        $workedStatuses = [
            DayAttendance::PRESENT, DayAttendance::LATE, DayAttendance::HALF_DAY, DayAttendance::SHORT,
        ];

        $rows = [];
        foreach ($users as $user) {
            $dayResults = $this->buildMonthlyDayResults(
                $user, $year, $month, $holidays, $analysisEndDate,
                $resolver, $policyResolver, $statusEngine
            );

            $present = $absent = $late = $holidaysWorked = $weeklyOffWorked = $workingDays = 0;
            $leave = 0.0;
            $paidLeave = 0.0;
            $lwp = 0.0;
            $otMinutes = 0;

            foreach ($dayResults as $dateString => $ctx) {
                if ($ctx['before_join'] || $ctx['after_termination']) {
                    continue;
                }
                // A register/summary for a period counts only the days inside it.
                if (($rangeFrom && $dateString < $rangeFrom->toDateString()) || ($rangeTo && $dateString > $rangeTo->toDateString())) {
                    continue;
                }

                /** @var DayAttendance $result */
                $result = $ctx['result'];
                $effective = $this->classifyDay($ctx);
                $hasPunch = $ctx['attendances']->isNotEmpty();
                $lf = $result->leave_fraction; // 0 / 0.5 / 1.0

                if ($lf > 0) {
                    $leave += $lf;
                    $lt = $ctx['leave']->leave_type ?? null;
                    $isPaid = is_numeric($lt)
                        ? (bool) ($paidById[$lt] ?? true)
                        : (bool) ($paidByName[$lt] ?? true);
                    if ($isPaid) {
                        $paidLeave += $lf;
                    } else {
                        $lwp += $lf;
                    }
                }

                if (in_array($effective, $workedStatuses, true)) {
                    // A present day may also carry a 0.5 leave (half-day worked the other half).
                    $present += (1.0 - $lf);
                    $otMinutes += $result->ot_minutes;
                    if ($result->late_minutes > 0) {
                        $late++;
                    }
                } elseif ($effective === DayAttendance::ABSENT) {
                    $absent++;
                } elseif ($effective === DayAttendance::ON_LEAVE) {
                    // Half-day leave with no punch: the worked half is a no-show.
                    if (in_array('half_day_leave_unworked', $result->flags, true)) {
                        $absent += (1.0 - $lf);
                    }
                }

                if ($ctx['holiday'] && $hasPunch) {
                    $holidaysWorked++;
                } elseif (! $ctx['holiday'] && ! $ctx['schedule']->isWorkingDay && $hasPunch) {
                    $weeklyOffWorked++;
                }

                // Scheduled working day (holiday/off-day excluded) -> Present + Absent + Leave.
                if ($ctx['schedule']->isWorkingDay && ! $ctx['holiday']) {
                    $workingDays++;
                }
            }

            $denom = $present + $absent;

            $rows[] = [
                'employee_name' => $user->name,
                'employee_id' => $user->employee_id,
                'department' => optional($user->department)->name ?? '—',
                'present' => $this->numify($present),
                'absent' => $this->numify($absent),
                'leave' => $this->numify($leave),
                'paid_leave' => $this->numify($paidLeave),
                'lwp' => $this->numify($lwp),
                'ot_hours' => round($otMinutes / 60, 1),
                'late' => $late,
                'holidays_worked' => $holidaysWorked,
                'weekly_off_worked' => $weeklyOffWorked,
                'working_days' => $workingDays,
                'attendance_percentage' => $denom > 0 ? round($present / $denom * 100, 1) : 0.0,
            ];
        }

        $rows = $this->withOvertimeAndReplacementTotals(
            $rows, $startOfMonth->copy()->max($rangeFrom?->copy()->startOfDay() ?? $startOfMonth),
            $endOfMonth->copy()->min($rangeTo?->copy()->endOfDay() ?? $endOfMonth)
        );

        $departmentName = null;
        if ($departmentId) {
            $departmentName = $users->first()?->department?->name
                ?? optional(Department::find($departmentId))->name;
        }

        return [
            'meta' => [
                'month' => $startOfMonth->format('F Y'),
                'from' => $startOfMonth->toDateString(),
                'to' => $endOfMonth->toDateString(),
                'generatedAt' => Carbon::now()->toIso8601String(),
                'departmentId' => $departmentId,
                'departmentName' => $departmentName,
            ],
            'rows' => $rows,
        ];
    }

    /**
     * The overtime and replacement-leave figures of the Summary (owner policy, hourly and day claims side by side):
     * OT Hours = approved HOURLY claims (working-day overtime and legacy minute-based requests, the minutes the approver
     * accepted); OT days paid for work on holidays and on rest days; replacement leave earned (by work date), used (by
     * replacement date) in the period, and the replacement still open that expires within the reminder window as of the period end.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function withOvertimeAndReplacementTotals(array $rows, CarbonInterface $from, CarbonInterface $to): array
    {
        $ids = array_map(fn ($r) => (string) $r['employee_id'], $rows);
        $earned = $used = [];
        $expiring = [];
        $ot = app(OvertimeTotals::class)->forEmployees($ids, $from, $to);
        if ($ids !== []) {
            CompOffLedger::query()->whereIn('user_id', $ids)->where('days', '>', 0)->whereBetween('work_date', [$from->toDateString(), $to->toDateString()])
                ->get(['user_id', 'days'])->each(function ($l) use (&$earned) {
                    $earned[(string) $l->user_id] = ($earned[(string) $l->user_id] ?? 0) + (float) $l->days;
                });
            ReplacementLeaveRequest::query()->whereIn('user_id', $ids)->where('status', 'approved')
                ->whereBetween('replacement_date', [$from->toDateString(), $to->toDateString()])->get(['user_id', 'days'])
                ->each(function ($r) use (&$used) {
                    $used[(string) $r->user_id] = ($used[(string) $r->user_id] ?? 0) + (float) $r->days;
                });
            $comp = app(CompOffService::class);
            foreach (CompOffLedger::query()->whereIn('user_id', $ids)->where('days', '>', 0)->distinct()->pluck('user_id') as $uid) {
                $expiring[(string) $uid] = $comp->expiringDays((string) $uid, $to);
            }
        }

        return array_map(function ($r) use ($ot, $earned, $used, $expiring) {
            $id = (string) $r['employee_id'];
            $r['ot_hours'] = round(($ot[$id]['minutes'] ?? 0) / 60, 1);

            return $r + [
                'ot_days_holiday' => round($ot[$id]['days_holiday_paid'] ?? 0, 1),
                'ot_days_rest' => round($ot[$id]['days_rest_paid'] ?? 0, 1),
                'repl_earned' => round($earned[$id] ?? 0, 1),
                'repl_used' => round($used[$id] ?? 0, 1),
                'repl_expiring' => round($expiring[$id] ?? 0, 1),
            ];
        }, $rows);
    }

    /**
     * Count total holiday days falling within a given month.
     */
    public function getTotalHolidayDays(int $year, int $month): int
    {
        $startOfMonth = Carbon::create($year, $month, 1)->startOfDay();
        $endOfMonth = $startOfMonth->copy()->endOfMonth()->endOfDay();
        $holidays = app(HolidayService::class)->forRange($startOfMonth, $endOfMonth);

        return $holidays->sum(function ($holiday) use ($year, $month) {
            $from = Carbon::parse($holiday->from_date);
            $to = Carbon::parse($holiday->to_date);

            // Limit to current year and month
            $startOfMonth = Carbon::create($year, $month, 1);
            $endOfMonth = Carbon::now()->year == $year && Carbon::now()->month == $month
                ? Carbon::today()
                : (clone $startOfMonth)->endOfMonth();

            if ($from > $endOfMonth || $to < $startOfMonth) {
                return 0;
            }

            $holidayStart = $from->greaterThan($startOfMonth) ? $from : $startOfMonth;
            $holidayEnd = $to->lessThan($endOfMonth) ? $to : $endOfMonth;

            return $holidayStart->diffInDays($holidayEnd) + 1;
        });
    }

    /**
     * Count weekend days in a given month, excluding days that overlap with holidays.
     */
    public function getWeekendDaysCount(int $year, int $month, array $weekendDays): int
    {
        $startOfMonth = Carbon::create($year, $month, 1);
        $endOfRange = Carbon::now()->year == $year && Carbon::now()->month == $month
            ? Carbon::today()
            : (clone $startOfMonth)->endOfMonth();

        // Fetch holiday ranges
        $holidayRanges = app(HolidayService::class)
            ->forRange($startOfMonth->copy()->startOfDay(), (clone $startOfMonth)->endOfMonth()->endOfDay())
            ->map(function ($holiday) use ($startOfMonth, $endOfRange) {
                $h = Carbon::parse($holiday->from_date);
                $t = Carbon::parse($holiday->to_date);

                return [
                    'start' => $h->greaterThan($startOfMonth) ? $h : $startOfMonth,
                    'end' => $t->lessThan($endOfRange) ? $t : $endOfRange,
                ];
            });

        $weekendCount = 0;
        $current = $startOfMonth->copy();

        while ($current <= $endOfRange) {
            $dayName = strtolower($current->format('l'));

            if (in_array($dayName, $weekendDays)) {
                $isInsideHoliday = $holidayRanges->contains(function ($range) use ($current) {
                    return $current->betweenIncluded($range['start'], $range['end']);
                });

                if (! $isInsideHoliday) {
                    $weekendCount++;
                }
            }

            $current->addDay();
        }

        return $weekendCount;
    }

    /**
     * Resolve the engine result for every day of the month for one user.
     *
     * One AttendanceStatusService pass per day, fed the same schedule / holiday /
     * leave / policy the grid uses, so every surface derives from one source.
     * Pass $until (e.g. "today") to stop at a date for current-month stats; pass
     * null for the whole month (grid).
     *
     * @return array<string, array{result: DayAttendance, holiday: ?object, leave: ?object, schedule: ShiftSchedule, attendances: Collection, before_join: bool, after_termination: bool}>
     */
    private function buildMonthlyDayResults(
        $user,
        int $year,
        int $month,
        $holidays,
        ?CarbonInterface $until,
        ScheduleResolver $resolver,
        PolicyResolver $policyResolver,
        AttendanceStatusService $statusEngine
    ): array {
        $daysInMonth = Carbon::create($year, $month)->daysInMonth;
        $joinDate = $user->date_of_joining ? Carbon::parse($user->date_of_joining)->startOfDay() : null;
        $lastWorking = $user->offboarding && $user->offboarding->last_working_date
            ? Carbon::parse($user->offboarding->last_working_date)->endOfDay()
            : null;

        $results = [];
        for ($day = 1; $day <= $daysInMonth; $day++) {
            $date = Carbon::create($year, $month, $day);
            if ($until !== null && $date->copy()->startOfDay()->greaterThan($until)) {
                continue;
            }
            $dateString = $date->toDateString();

            $schedule = $resolver->resolve($user->id, $date);

            $attendancesForDate = $user->attendances
                ->filter(fn ($a) => Carbon::parse($a->date)->isSameDay($date))
                ->sortBy('punchin')
                ->values();

            $holiday = $holidays->first(fn ($h) => $date->between(
                Carbon::parse($h->from_date)->startOfDay(),
                Carbon::parse($h->to_date)->endOfDay()
            ));
            $leave = $user->leaves->first(fn ($l) => $date->between(
                Carbon::parse($l->from_date)->startOfDay(),
                Carbon::parse($l->to_date)->endOfDay()
            ));

            $policy = $attendancesForDate->isNotEmpty()
                ? $policyResolver->resolve($user->id, $date)
                : null;

            $leaveFraction = 0.0;
            $leaveSession = null;
            if ($leave) {
                $leaveFraction = $leave->is_half_day ? 0.5 : 1.0;
                $leaveSession = $leave->half_day_session;
            }

            $result = $statusEngine->resolve(
                $attendancesForDate,
                $schedule,
                isHoliday: (bool) $holiday,
                isOnLeave: (bool) $leave,
                policy: $policy,
                leaveFraction: $leaveFraction,
                leaveSession: $leaveSession,
            );

            $results[$dateString] = [
                'result' => $result,
                'holiday' => $holiday,
                'leave' => $leave,
                'schedule' => $schedule,
                'attendances' => $attendancesForDate,
                'before_join' => $joinDate !== null && $date->copy()->startOfDay()->lessThan($joinDate),
                'after_termination' => $lastWorking !== null && $date->copy()->startOfDay()->greaterThan($lastWorking),
            ];
        }

        return $results;
    }

    /**
     * Present a day-count as an int when whole (clean "5" in UI/JSON) and a
     * 1-decimal float only when fractional (half-day leaves → "4.5").
     */
    private function numify(float $value): int|float
    {
        $rounded = round($value, 1);

        return $rounded == (int) $rounded ? (int) $rounded : $rounded;
    }

    /**
     * Decide what a day MEANS (effective status) so the grid and the dashboard
     * can't diverge — both consume this one classifier. Standard precedence:
     * holiday and weekly-off outrank leave (leave isn't consumed on a non-working
     * day); leave only paints a working day. A punch on an approved-leave day is a
     * conflict left "On Leave" for the Phase B exceptions workflow to reconcile —
     * it is NOT silently relabeled present here.
     *
     * @return string a DayAttendance::* constant
     */
    private function classifyDay(array $ctx): string
    {
        /** @var DayAttendance $result */
        $result = $ctx['result'];
        $hasPunch = $ctx['attendances']->isNotEmpty();

        if ($ctx['holiday']) {
            // Worked on a holiday -> present-day ("Present on Holiday"); otherwise Holiday.
            return $hasPunch ? DayAttendance::PRESENT : DayAttendance::HOLIDAY;
        }

        if (! $ctx['schedule']->isWorkingDay) {
            // Off/weekend: engine already returns PRESENT if punched (off-day work) else WEEKEND.
            return $result->status;
        }

        if ($ctx['leave']) {
            return DayAttendance::ON_LEAVE;
        }

        return $result->status; // PRESENT / LATE / HALF_DAY / SHORT / ABSENT
    }

    /**
     * Map an effective status (+ display context) to the grid's [symbol, remarks].
     *
     * @return array{0: string, 1: string}
     */
    private function mapStatusToDisplay(string $effective, $holiday, $leave, $leaveTypes, Carbon $date, int $worked): array
    {
        $isToday = now()->toDateString() === $date->toDateString();

        switch ($effective) {
            case DayAttendance::HOLIDAY:
                return [AttendanceSymbol::FESTIVAL, AttendanceSymbol::TERM_FESTIVAL];

            case DayAttendance::ON_LEAVE:
                // The leave type's configured symbol (§ × □ ■ ◎ △). A type with none gets its
                // own fallback, never '/', which is the weekly off / rest day.
                $configured = $leave
                    ? $leaveTypes->first(fn ($t) => (string) $t->id === (string) $leave->leave_type || $t->type === $leave->leave_type)?->symbol
                    : null;

                return [AttendanceSymbol::forLeaveSymbol($configured), AttendanceSymbol::TERM_ON_LEAVE];

            case DayAttendance::WEEKEND:
            case DayAttendance::DAY_OFF:
                return [AttendanceSymbol::DAY_OFF, AttendanceSymbol::TERM_DAY_OFF];

            case DayAttendance::ABSENT:
                return [AttendanceSymbol::ABSENT, AttendanceSymbol::TERM_ABSENT];

            default: // worked-day statuses: present / late / half_day / short
                if ($worked > 0) {
                    $remarks = $holiday ? 'Present on Holiday' : 'Present';
                } else {
                    $remarks = $isToday ? 'Currently Working' : 'Not Punched Out';
                }

                return [AttendanceSymbol::PRESENT, $remarks];
        }
    }
}
