<?php

return [
    'refused' => [
        'working_day' => 'Overtime applies only to work on your rest days and holidays.',
        'no_punch' => 'There is no punch on this date, so there is no work to claim.',
        'already_claimed' => 'This day has already been claimed.',
        'under_minimum' => 'At least :hours hours of work are needed to claim a day.',
        'punch_out_required' => 'A final punch-out is missing. Correct your attendance before claiming overtime.',
        'pay_needs_punch_out' => 'Overtime pay cannot be approved for a legacy declared end time until the missing punch-out is corrected.',
        'holiday_pay_only' => 'Holiday work is compensated with overtime pay only.',
        'compensation_required' => 'Choose overtime pay or replacement leave.',
        // Hourly overtime on a working day.
        'under_minimum_hourly' => 'At least :minutes minutes of work after your shift end (:end) are needed to claim overtime.',
        'minutes_required' => 'Enter how much overtime you are claiming.',
        'minutes_over_eligible' => 'You can claim at most :max for this day.',
        'minutes_under_block' => 'Claim at least :minutes minutes.',
        'minutes_step' => 'Claim in steps of :step minutes.',
        'hourly_pay_only' => 'Overtime on a working day is paid by the hour.',
    ],
    'replacement' => [
        'not_working_day' => 'Replacement leave can only be taken on a day you are rostered to work.',
        'holiday' => 'That date is a holiday; choose a rostered working day.',
        'in_past' => 'Choose today or a future date.',
        'no_credit' => 'You do not have enough replacement leave for that.',
        'half_day_only' => 'A half-day credit can only be used as a half day.',
        'duplicate' => 'You already have a replacement request for that date.',
        'on_leave' => 'You are already on leave on that date.',
        'credit_unavailable' => 'That credit is no longer available (used, reserved by another request or expired). Choose another one.',
    ],
];
