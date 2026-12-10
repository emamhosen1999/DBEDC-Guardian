<?php

/*
|--------------------------------------------------------------------------
| Overtime claims: hourly AND daily, side by side (owner decisions 2026-10-15 / 2026-10-16)
|--------------------------------------------------------------------------
| - DAY claims (Bangladesh Labour Act s.103): a day WORKED (punch evidence) that is a holiday (overtime pay only) or a
|   rostered rest day (overtime pay OR replacement leave), credited 1 / 0.5 day.
| - HOURLY claims (s.108): on a rostered WORKING day, the minutes worked beyond the rostered shift end, paid by the hour.
| HR can tune every number here.
*/
return [
    // Hourly overtime on a working day: minutes beyond the rostered shift end, from the punches.
    'hourly' => [
        'min_block_minutes' => (int) env('OT_HOURLY_MIN_BLOCK_MINUTES', 30), // less than this (after rounding) cannot be claimed
        'rounding_minutes' => (int) env('OT_HOURLY_ROUNDING_MINUTES', 15), // eligible minutes are rounded DOWN to this step
        'daily_cap_minutes' => (int) env('OT_HOURLY_DAILY_CAP_MINUTES', 120), // s.100: the working day is capped at 10 h
        'document_required' => (bool) env('OT_HOURLY_DOCUMENT_REQUIRED', true), // owner rule: overtime always needs an application image
        'remind_unclaimed' => (bool) env('OT_HOURLY_REMIND_UNCLAIMED', true), // include working-day overtime in the next-morning reminder
    ],

    // Day credit from the time worked against the usual shift length.
    'full_day_fraction' => (float) env('OT_FULL_DAY_FRACTION', 0.5), // worked >= this share of the shift = 1 day
    'min_minutes' => (int) env('OT_MIN_MINUTES', 120), // 2 h; between this and the full-day share = 0.5 day, below = no claim

    // A holiday or rest day with a punch-in but no punch-out can still be claimed: the employee declares the end time, the claim is
    // flagged for the approver (who can accept or adjust it). Holiday overtime on a declared end time is always allowed (owner rule).
    // For OVERTIME PAY on a rostered REST day the same applies by default; set to false to refuse rest-day pay until the punch-out is
    // corrected (replacement leave is still claimable). ASSUMPTION to confirm with the owner.
    'allow_ot_pay_without_punch_out' => (bool) env('OT_ALLOW_PAY_WITHOUT_PUNCH_OUT', true),

    // Replacement credit.
    'replacement_expiry_days' => (int) env('REPLACEMENT_EXPIRY_DAYS', 60),
    'replacement_reminder_days' => [14, 3],

    // How far back a day can still be claimed, and how far back the "worked, not claimed" helper and its reminder look.
    'claim_window_days' => (int) env('OT_CLAIM_WINDOW_DAYS', 14),

    // Next-morning reminder for overtime that has not been claimed (rest day / holiday; working day per hourly.remind_unclaimed).
    'unclaimed_reminder_enabled' => (bool) env('OT_UNCLAIMED_REMINDER', true),
    'unclaimed_reminder_time' => env('OT_UNCLAIMED_REMINDER_TIME', '09:00'),
];
