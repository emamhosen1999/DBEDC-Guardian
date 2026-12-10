<?php

namespace App\Services\Leave;

use App\Models\HRM\Leave;
use App\Models\User;
use App\Services\Attendance\HolidayService;
use Carbon\Carbon;

class LeaveOverlapService
{
    /**
     * Check for overlapping leaves for a user
     */
    public function checkOverlappingLeaves(string $userId, Carbon $fromDate, Carbon $toDate, ?int $excludeLeaveId = null): array
    {
        $query = Leave::with('employee')
            ->join('leave_settings', 'leaves.leave_type', '=', 'leave_settings.id')
            ->select('leaves.*', 'leave_settings.type as leave_type')
            ->where('leaves.user_id', $userId)
            ->whereRaw('LOWER(leaves.status) IN (?, ?, ?)', ['new', 'pending', 'approved'])
            ->whereDate('leaves.from_date', '<=', $toDate->toDateString())
            ->whereDate('leaves.to_date', '>=', $fromDate->toDateString());

        if ($excludeLeaveId) {
            $query->where('leaves.id', '!=', $excludeLeaveId);
        }

        $overlapping = $query->get();

        if ($overlapping->isEmpty()) {
            return [];
        }

        return $overlapping->map(function ($leave) {
            // Convert string dates to Carbon instances if they're not already
            $fromDate = $leave->from_date instanceof Carbon ? $leave->from_date : new Carbon($leave->from_date);
            $toDate = $leave->to_date instanceof Carbon ? $leave->to_date : new Carbon($leave->to_date);

            return $fromDate->equalTo($toDate)
                ? "\"{$leave->leave_type}\" leave already exists for: ".$fromDate->format('Y-m-d')
                : "\"{$leave->leave_type}\" leave already exists from ".$fromDate->format('Y-m-d').' to '.$toDate->format('Y-m-d');
        })->toArray();
    }

    public function checkOverLappingHoliday(Carbon $fromDate, Carbon $toDate, ?int $excludeHolidayId = null): array
    {
        return app(HolidayService::class)
            ->forRange($fromDate, $toDate)
            ->reject(fn ($holiday): bool => $excludeHolidayId !== null && (int) $holiday->id === $excludeHolidayId)
            ->map(function ($holiday): string {
                $holidayFrom = Carbon::parse($holiday->from_date);
                $holidayTo = Carbon::parse($holiday->to_date);

                return $holidayFrom->equalTo($holidayTo)
                    ? "\"{$holiday->title}\" holiday on this date: ".$holidayFrom->format('Y-m-d')
                    : "\"{$holiday->title}\" holiday on these dates: ".$holidayFrom->format('Y-m-d').' to '.$holidayTo->format('Y-m-d');
            })
            ->all();
    }

    /**
     * Non-blocking team-conflict advisory: teammates (same department) with
     * pending/approved leave overlapping the requested range. Returned as
     * warnings — informs the approver, never blocks the request.
     */
    public function teamConflictWarnings(string|int $userId, Carbon $fromDate, Carbon $toDate): array
    {
        $departmentId = User::where('employee_id', $userId)->value('department_id');
        if (! $departmentId) {
            return [];
        }

        $threshold = max(1, (int) config('leave.team_conflict_warn_threshold', 1));

        $conflicts = Leave::query()
            ->join('users', 'users.employee_id', '=', 'leaves.user_id')
            ->where('users.department_id', $departmentId)
            ->where('leaves.user_id', '!=', (string) $userId)
            ->whereIn('leaves.status', ['pending', 'approved'])
            ->where('leaves.from_date', '<=', $toDate)
            ->where('leaves.to_date', '>=', $fromDate)
            ->select('users.name', 'leaves.from_date', 'leaves.to_date', 'leaves.status')
            ->limit(10)
            ->get();

        if ($conflicts->count() < $threshold) {
            return [];
        }

        return $conflicts->map(function ($row) {
            $from = Carbon::parse($row->from_date)->format('Y-m-d');
            $to = Carbon::parse($row->to_date)->format('Y-m-d');
            $range = $from === $to ? $from : "{$from} to {$to}";

            return "{$row->name} also has {$row->status} leave ({$range}) in your team.";
        })->all();
    }

    /**
     * Return conflicts with active leave requests; public holidays are excluded
     * from charged days by LeaveDayCalculator, not treated as conflicts.
     */
    public function getOverlapErrorMessage(string $userId, Carbon $fromDate, Carbon $toDate, ?int $excludeLeaveId = null): ?string
    {
        $overlapsLeave = $this->checkOverlappingLeaves($userId, $fromDate, $toDate, $excludeLeaveId);

        return empty($overlapsLeave) ? null : implode(', ', $overlapsLeave);
    }
}
