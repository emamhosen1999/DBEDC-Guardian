<?php

namespace App\Notifications\Attendance;

use App\Notifications\Concerns\DeliversViaPreferences;
use App\Services\Attendance\OvertimeService;
use App\Services\Notification\Push\PushMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/** Next-morning nudge: overtime (a rest day, a holiday, or time past the shift end on a working day) not yet claimed. */
class OvertimeUnclaimedReminderNotification extends Notification implements ShouldQueue
{
    use DeliversViaPreferences, Queueable;

    // Declared as properties with defaults (not promoted) so a reminder queued before this change still unserializes.
    /** Hourly claim: the claimable minutes past the shift end (null for a day claim). */
    public ?int $minutes = null;

    public string $dayType = 'rest_day';

    public function __construct(public string $workDate, public float $credit, public bool $punchOutMissing = false, ?int $minutes = null, string $dayType = 'rest_day')
    {
        $this->minutes = $minutes;
        $this->dayType = $dayType;
    }

    public function typeKey(): string
    {
        return 'attendance.overtime_unclaimed';
    }

    public function toArray(object $notifiable): array
    {
        $hourly = $this->minutes !== null || $this->dayType === 'working_day';
        $body = match (true) {
            $hourly && $this->punchOutMissing => "You worked on {$this->workDate} but there is no punch-out. Claim your overtime hours on the end time you declare.",
            $hourly => 'You worked '.OvertimeService::duration((int) $this->minutes).' past your shift end on '.$this->workDate.'. You can claim it as overtime pay.',
            $this->punchOutMissing => "You worked on {$this->workDate} (rest day) but there is no punch-out. Claim replacement leave on the end time you declare.",
            default => 'You worked on '.$this->workDate.'. You can claim '.rtrim(rtrim(number_format($this->credit, 1), '0'), '.').' day(s) as overtime pay or replacement leave.',
        };

        return [
            'type_key' => $this->typeKey(),
            'title' => ($hourly ? 'Overtime on ' : 'Work on ').$this->workDate.' not claimed yet',
            'body' => $body,
            'url' => '/attendance-employee?claim='.$this->workDate,
            'work_date' => $this->workDate,
        ];
    }

    public function toPush(object $notifiable): PushMessage
    {
        $d = $this->toArray($notifiable);

        return new PushMessage($d['title'], $d['body'], ['type_key' => $d['type_key'], 'url' => $d['url'], 'work_date' => $this->workDate]);
    }
}
