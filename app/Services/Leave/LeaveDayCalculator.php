<?php

namespace App\Services\Leave;

use App\Services\Attendance\Contracts\ScheduleResolver;
use App\Services\Attendance\HolidayService;
use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * Server-authoritative leave day-count.
 *
 * Counts the employee's roster WORKING days in [from,to] (excludes their
 * weekly-off via ScheduleResolver and holidays via HolidayService). A half-day
 * leave (single date) is 0.5 when that date is a working day, else 0.
 *
 * The client-supplied daysCount is no longer trusted — this is the source.
 */
class LeaveDayCalculator
{
    public function __construct(
        private ScheduleResolver $scheduleResolver,
        private HolidayService $holidayService,
    ) {}

    public function compute(string $userId, CarbonInterface $from, CarbonInterface $to, bool $isHalfDay = false): float
    {
        return array_sum($this->computeByMonth($userId, $from, $to, $isHalfDay));
    }

    /**
     * @return array<int, float> Working leave days keyed by calendar month number
     */
    public function computeByMonth(
        string $userId,
        CarbonInterface $from,
        CarbonInterface $to,
        bool $isHalfDay = false
    ): array {
        $start = $from->copy()->startOfDay();
        $end = $to->copy()->startOfDay();
        if ($end->lessThan($start)) {
            return [];
        }

        $holidays = $this->holidayService->forRange($start, $end->copy()->endOfDay());

        $workingDaysByMonth = [];
        for ($date = $start->copy(); $date->lte($end); $date->addDay()) {
            if ($this->isHoliday($date, $holidays)) {
                continue;
            }
            if (! $this->scheduleResolver->resolve($userId, $date)->isWorkingDay) {
                continue;
            }
            $month = (int) $date->month;
            $workingDaysByMonth[$month] = ($workingDaysByMonth[$month] ?? 0.0) + 1.0;
        }

        if ($isHalfDay) {
            $firstWorkingMonth = array_key_first($workingDaysByMonth);

            return $firstWorkingMonth === null ? [] : [$firstWorkingMonth => 0.5];
        }

        return $workingDaysByMonth;
    }

    private function isHoliday(CarbonInterface $date, $holidays): bool
    {
        return $holidays->contains(fn ($h) => $date->between(
            Carbon::parse($h->from_date)->startOfDay(),
            Carbon::parse($h->to_date)->endOfDay()
        ));
    }
}
