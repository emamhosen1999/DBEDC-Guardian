<?php

namespace App\Services\Attendance;

use App\Models\HRM\OvertimeRequest;
use Carbon\CarbonInterface;

/**
 * Approved overtime in a period, the ONE definition behind My Attendance (web and mobile), the Employee Dashboard, the register
 * Summary and payroll (owner decision 2026-10-16: hourly and day claims side by side):
 *  - hours: approved HOURLY claims (working-day claims and legacy minute-based requests), the minutes the approver accepted;
 *  - days: approved DAY claims (holiday / rest day), split into paid as overtime and taken as replacement leave.
 * Pending, rejected and cancelled claims never count.
 */
class OvertimeTotals
{
    /**
     * @param  list<string>  $userIds
     * @return array<string, array{minutes: int, hours: float, days: float, days_paid: float, days_replacement: float, days_holiday_paid: float, days_rest_paid: float}>
     */
    public function forEmployees(array $userIds, CarbonInterface $from, CarbonInterface $to): array
    {
        $out = [];
        if ($userIds === []) {
            return $out;
        }
        $rows = OvertimeRequest::query()->whereIn('user_id', array_map('strval', $userIds))->where('status', 'approved')
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->get(['user_id', 'claim_type', 'compensation', 'day_credit', 'requested_minutes', 'approved_minutes']);

        foreach ($rows as $o) {
            $id = (string) $o->user_id;
            $t = $out[$id] ?? self::empty();
            if ($o->isHourly()) {
                $t['minutes'] += $o->payableMinutes();
            } else {
                $credit = (float) $o->day_credit;
                $t['days'] += $credit;
                if ($o->compensation === 'replacement') {
                    $t['days_replacement'] += $credit;
                } else {
                    $t['days_paid'] += $credit;
                    $t[$o->claim_type === 'holiday' ? 'days_holiday_paid' : 'days_rest_paid'] += $credit;
                }
            }
            $out[$id] = $t;
        }
        foreach ($out as $id => $t) {
            $out[$id]['hours'] = round($t['minutes'] / 60, 2);
        }

        return $out;
    }

    /** @return array{minutes: int, hours: float, days: float, days_paid: float, days_replacement: float, days_holiday_paid: float, days_rest_paid: float} */
    public function forEmployee(string $userId, CarbonInterface $from, CarbonInterface $to): array
    {
        return $this->forEmployees([$userId], $from, $to)[$userId] ?? self::empty();
    }

    public static function empty(): array
    {
        return ['minutes' => 0, 'hours' => 0.0, 'days' => 0.0, 'days_paid' => 0.0, 'days_replacement' => 0.0, 'days_holiday_paid' => 0.0, 'days_rest_paid' => 0.0];
    }
}
