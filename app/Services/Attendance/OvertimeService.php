<?php

namespace App\Services\Attendance;

use App\Http\Controllers\Api\V1\AttendanceRequestController;
use App\Http\Controllers\HRM\OvertimeController;
use App\Models\HRM\OvertimeRequest;
use App\Models\User;
use App\Notifications\Attendance\TimeCorrectionDecidedNotification;
use App\Notifications\Attendance\TimeCorrectionRequestedNotification;
use App\Services\Attachments\AttachmentRejected;
use App\Services\Attachments\AttachmentService;
use App\Services\Realtime\RealtimeSignal;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * SINGLE PIPELINE for overtime claims/decisions. Every side effect — state
 * transition (via {@see AttendanceApprovalService}), replacement-leave credit, the
 * recipient NOTIFICATION (request → the approver; decision → the requester), and
 * the realtime {@see RealtimeSignal} marker — lives here so it fires exactly once
 * whether the call came from the web ({@see OvertimeController})
 * or the mobile ({@see AttendanceRequestController})
 * controller. Realtime contract (do NOT change): overtime signals attendance/all;
 * actorId is the ACTING user for self-echo suppression.
 *
 * Two kinds of claim live side by side (owner decision 2026-10-16):
 *  - HOURLY: minutes beyond the rostered shift end on a working day, paid by the hour (legacy minute-based requests are
 *    hourly claims too);
 *  - DAY: work on a holiday (pay) or a rostered rest day (pay or replacement leave), credited 1 / 0.5 day.
 * Both need a clear supporting document (hourly: per config) and go through the same approval chain and notifications.
 */
class OvertimeService
{
    public function __construct(
        private readonly AttendanceApprovalService $approvals,
        private readonly CompOffService $compOff,
        private readonly RealtimeSignal $signal,
        private readonly OvertimeEligibilityService $eligibility,
        private readonly AttachmentService $attachments,
    ) {}

    /**
     * @param  array{date: string, compensation?: ?string, minutes?: ?int, reason?: ?string, attachment_tokens?: list<string>}  $data
     *
     * @throws ValidationException when the day cannot be claimed
     * @throws AttachmentRejected when the document is missing or not clear
     */
    public function request(string $userId, array $data): OvertimeRequest
    {
        $date = Carbon::parse($data['date'])->startOfDay();

        $check = $this->eligibility->evaluate($userId, $date);
        if (($check['claim_kind'] ?? 'day') === 'hourly') {
            return $this->requestHourly($userId, $data, $date, $check);
        }
        if (! $check['eligible'] || $check['credit'] <= 0) {
            throw ValidationException::withMessages(['date' => [$check['message'] ?? __('overtime.refused.working_day')]]);
        }

        $compensation = $data['compensation'] ?? null;
        if ($compensation === null || $compensation === '') {
            throw ValidationException::withMessages(['compensation' => [__('overtime.refused.compensation_required')]]);
        }
        if (! in_array($compensation, $check['compensations'], true)) {
            $msg = match (true) {
                $check['day_type'] === OvertimeEligibilityService::HOLIDAY => __('overtime.refused.holiday_pay_only'),
                default => __('overtime.refused.compensation_required'),
            };
            throw ValidationException::withMessages(['compensation' => [$msg]]);
        }

        // Every claim carries a clear application image or document.
        $staged = $this->attachments->resolve((array) ($data['attachment_tokens'] ?? []), $userId);
        if ($staged->isEmpty()) {
            throw new AttachmentRejected(__('attachments.errors.required'), 'required');
        }

        $ot = DB::transaction(function () use ($userId, $data, $date, $check, $compensation, $staged) {
            $ot = OvertimeRequest::create([
                'user_id' => $userId, 'date' => $date->toDateString(),
                'requested_minutes' => (int) $check['worked_minutes'],
                'reason' => $data['reason'] ?? ($check['day_type'] === OvertimeEligibilityService::HOLIDAY ? 'Worked on a holiday' : 'Worked on a rest day'),
                'claim_type' => $check['day_type'], 'compensation' => $compensation,
                'day_credit' => $check['credit'], 'original_day_credit' => $check['credit'],
                'end_time_declared' => false, 'declared_end_at' => null,
            ]);
            $this->approvals->submit($ot);
            $this->attachments->attach($ot, $staged, $userId);

            return $ot;
        });
        $ot->refresh();

        return $this->afterSubmit($ot, $userId);
    }

    /**
     * An hourly claim on a working day: up to the eligible minutes (beyond the shift end, rounded down, capped), from the
     * minimum block, in whole rounding steps; paid as overtime. The final session must have a recorded punch-out.
     */
    private function requestHourly(string $userId, array $data, Carbon $date, array $check): OvertimeRequest
    {
        $rules = $check['rules'] ?? $this->eligibility->hourlyRules();
        if (in_array($check['code'], ['no_punch', 'already_claimed'], true)) {
            throw ValidationException::withMessages(['date' => [$check['message']]]);
        }
        if (! $check['eligible']) {
            throw ValidationException::withMessages(['date' => [$check['message'] ?? __('overtime.refused.no_punch')]]);
        }
        if (! empty($data['compensation']) && $data['compensation'] !== 'payment') {
            throw ValidationException::withMessages(['compensation' => [__('overtime.refused.hourly_pay_only')]]);
        }

        $minutes = (int) ($data['minutes'] ?? 0);
        $max = (int) $check['eligible_minutes'];
        $error = match (true) {
            $minutes <= 0 => __('overtime.refused.minutes_required'),
            $minutes > $max => __('overtime.refused.minutes_over_eligible', ['max' => self::duration($max)]),
            $minutes < $rules['min_block_minutes'] => __('overtime.refused.minutes_under_block', ['minutes' => $rules['min_block_minutes']]),
            $minutes % $rules['rounding_minutes'] !== 0 => __('overtime.refused.minutes_step', ['step' => $rules['rounding_minutes']]),
            default => null,
        };
        if ($error !== null) {
            throw ValidationException::withMessages(['minutes' => [$error]]);
        }

        $staged = $this->attachments->resolve((array) ($data['attachment_tokens'] ?? []), $userId);
        if ($staged->isEmpty() && $rules['document_required']) {
            throw new AttachmentRejected(__('attachments.errors.required'), 'required');
        }

        $ot = DB::transaction(function () use ($userId, $data, $date, $check, $minutes, $staged) {
            $ot = OvertimeRequest::create([
                'user_id' => $userId, 'date' => $date->toDateString(),
                'requested_minutes' => $minutes, 'eligible_minutes' => (int) $check['eligible_minutes'],
                'reason' => $data['reason'] ?? 'Worked beyond the shift end',
                'claim_type' => OvertimeRequest::WORKING_DAY, 'compensation' => 'payment',
                'end_time_declared' => false,
                'declared_end_at' => null,
            ]);
            $this->approvals->submit($ot);
            if ($staged->isNotEmpty()) {
                $this->attachments->attach($ot, $staged, $userId);
            }

            return $ot;
        });
        $ot->refresh();

        return $this->afterSubmit($ot, $userId);
    }

    /** "1 h 30 min" for messages. */
    public static function duration(int $minutes): string
    {
        $h = intdiv($minutes, 60);
        $m = $minutes % 60;

        return trim(($h > 0 ? $h.' h ' : '').($m > 0 || $h === 0 ? $m.' min' : ''));
    }

    /** Notify the first approver and signal the queues, for any kind of claim. */
    private function afterSubmit(OvertimeRequest $ot, string $userId): OvertimeRequest
    {
        // Request → notify the first approver in the chain (skip when auto-approved:
        // an empty chain means no manager/HR on record, nobody to notify).
        if ($ot->status !== 'approved') {
            $firstApprover = collect($ot->approval_chain ?? [])->firstWhere('level', 1);
            if ($firstApprover && isset($firstApprover['approver_id'])) {
                $approver = User::find($firstApprover['approver_id']);
                if ($approver) {
                    $this->notify(
                        $approver,
                        new TimeCorrectionRequestedNotification($ot->id, User::find($userId)?->name),
                        "TimeCorrectionRequestedNotification failed for overtime #{$ot->id}"
                    );
                }
            }
        }

        // Living update: the approver's overtime queue subscribes to attendance/all.
        $this->signal->touch('attendance', 'all', $userId, 'overtime_apply');

        return $ot;
    }

    /**
     * @param  ?string  $compensation  the approver's confirmation (defaults to what the employee chose)
     * @param  ?float  $adjustedCredit  1 or 0.5, only with a reason (declared end times the approver does not fully accept)
     * @param  ?int  $adjustedMinutes  hourly claims: fewer minutes than claimed, only with a reason
     */
    public function approve(OvertimeRequest $ot, User $approver, ?string $comments, bool $grantCompOff = false, ?string $compensation = null, ?float $adjustedCredit = null, ?string $adjustReason = null, ?int $adjustedMinutes = null): array
    {
        if ($ot->isHourly()) {
            if ($compensation !== null && $compensation !== 'payment') {
                return ['success' => false, 'message' => __('overtime.refused.hourly_pay_only')];
            }
            if ($adjustedMinutes !== null && $adjustedMinutes !== (int) $ot->requested_minutes) {
                if ($adjustedMinutes < 0 || $adjustedMinutes > (int) $ot->requested_minutes) {
                    return ['success' => false, 'message' => 'The approved overtime can only be less than or equal to what was claimed.'];
                }
                if (trim((string) $adjustReason) === '') {
                    return ['success' => false, 'message' => 'Say why the overtime is changed.'];
                }
            }
        } else {
            if ($compensation !== null && $compensation !== $ot->compensation) {
                $allowed = $ot->claim_type === OvertimeEligibilityService::HOLIDAY ? ['payment'] : ['payment', 'replacement'];
                if (! in_array($compensation, $allowed, true)) {
                    return ['success' => false, 'message' => __('overtime.refused.holiday_pay_only')];
                }
                if ($compensation === 'payment' && $ot->end_time_declared && $ot->claim_type === OvertimeEligibilityService::REST_DAY && ! config('overtime_claims.allow_ot_pay_without_punch_out')) {
                    return ['success' => false, 'message' => __('overtime.refused.pay_needs_punch_out')];
                }
            }
            if ($adjustedCredit !== null && abs($adjustedCredit - (float) $ot->day_credit) > 0.001) {
                if (! in_array($adjustedCredit, [0.5, 1.0], true)) {
                    return ['success' => false, 'message' => 'The credit can only be a full or a half day.'];
                }
                if (trim((string) $adjustReason) === '') {
                    return ['success' => false, 'message' => 'Say why the credit is changed.'];
                }
            }
        }

        $res = $this->approvals->approve($ot, $approver, $comments);
        if (($res['status'] ?? null) === 'approved') {
            $ot->refresh();
            if ($ot->isHourly()) {
                $this->settleHourly($ot, $approver, $adjustedMinutes, $adjustReason);
            } else {
                $this->settle($ot, $approver, $compensation, $adjustedCredit, $adjustReason);
            }

            // Decision → notify the requester their overtime was approved.
            $requester = User::find($ot->user_id);
            if ($requester) {
                $this->notify(
                    $requester,
                    new TimeCorrectionDecidedNotification($ot->id, 'approved'),
                    "TimeCorrectionDecidedNotification(approved) failed for overtime #{$ot->id}"
                );
            }
        }

        if ($res['success'] ?? false) {
            // Living update: employee's My Requests + the approver queue watch attendance/all.
            $this->signal->touch('attendance', 'all', $approver->id, 'overtime_approve');
        }

        return $res;
    }

    /** Final approval of an hourly claim (incl. a legacy request): the minutes that count, adjusted only with a recorded reason. */
    private function settleHourly(OvertimeRequest $ot, User $approver, ?int $adjustedMinutes, ?string $adjustReason): void
    {
        $updates = ['approved_minutes' => (int) $ot->requested_minutes];
        if ($adjustedMinutes !== null && $adjustedMinutes !== (int) $ot->requested_minutes) {
            $updates = [
                'approved_minutes' => $adjustedMinutes, 'credit_adjusted_by' => (string) $approver->employee_id,
                'credit_adjusted_at' => now(), 'credit_adjust_reason' => trim((string) $adjustReason),
            ];
        }
        $ot->update($updates);
    }

    /** Final approval of a day-based claim: confirmed compensation, adjusted credit, and the replacement credit itself. */
    private function settle(OvertimeRequest $ot, User $approver, ?string $compensation, ?float $adjustedCredit, ?string $adjustReason): void
    {
        $updates = [];
        if ($compensation !== null && $compensation !== $ot->compensation) {
            $updates['compensation'] = $compensation;
        }
        if ($adjustedCredit !== null && abs($adjustedCredit - (float) $ot->day_credit) > 0.001) {
            $updates += [
                'day_credit' => $adjustedCredit, 'credit_adjusted_by' => (string) $approver->employee_id,
                'credit_adjusted_at' => now(), 'credit_adjust_reason' => trim((string) $adjustReason),
            ];
        }
        if ($updates) {
            $ot->update($updates);
        }

        if ($ot->compensation === 'replacement' && ! $ot->comp_off_granted) {
            $this->compOff->credit((string) $ot->user_id, (float) $ot->day_credit, 'overtime', $ot->id, 'Rest day worked '.$ot->date->toDateString(), $ot->date);
            $ot->update(['comp_off_granted' => true]);
        }
    }

    public function reject(OvertimeRequest $ot, User $approver, string $reason): array
    {
        $res = $this->approvals->reject($ot, $approver, $reason);

        if ($res['success'] ?? false) {
            // Decision → notify the requester their overtime was rejected.
            $requester = User::find($ot->user_id);
            if ($requester) {
                $this->notify(
                    $requester,
                    new TimeCorrectionDecidedNotification($ot->id, 'rejected'),
                    "TimeCorrectionDecidedNotification(rejected) failed for overtime #{$ot->id}"
                );
            }

            // Living update: employee's My Requests + the approver queue watch attendance/all.
            $this->signal->touch('attendance', 'all', $approver->id, 'overtime_reject');
        }

        return $res;
    }

    private function notify(User $user, $notification, string $context): void
    {
        try {
            $user->notify($notification);
        } catch (\Throwable $exception) {
            Log::error($context, ['error' => $exception->getMessage()]);
        }
    }
}
