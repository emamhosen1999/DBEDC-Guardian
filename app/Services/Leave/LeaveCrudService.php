<?php

namespace App\Services\Leave;

use App\Models\HRM\Leave;
use App\Models\HRM\LeaveSetting;
use App\Models\User;
use App\Services\Access\DepartmentScope;
use App\Services\Attachments\AttachmentRejected;
use App\Services\Attachments\AttachmentRequirement;
use App\Services\Attachments\AttachmentService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class LeaveCrudService
{
    protected LeaveApprovalService $approvalService;

    protected LeaveOverlapService $overlapService;

    protected LeaveDayCalculator $dayCalculator;

    protected LeaveAuditService $audit;

    protected LeaveLedgerService $ledger;

    public function __construct(
        LeaveApprovalService $approvalService,
        LeaveOverlapService $overlapService,
        LeaveDayCalculator $dayCalculator,
        LeaveAuditService $audit,
        LeaveLedgerService $ledger
    ) {
        $this->approvalService = $approvalService;
        $this->overlapService = $overlapService;
        $this->dayCalculator = $dayCalculator;
        $this->audit = $audit;
        $this->ledger = $ledger;
    }

    /**
     * Post a consumption transaction for an approved leave (net-idempotent).
     */
    private function postConsumption(Leave $leave): void
    {
        $this->ledger->consume($leave);
    }

    /**
     * Request-time eligibility gate: gender restriction and minimum service.
     *
     * @throws \RuntimeException 422 when the employee is not eligible
     */
    private function assertEligible(?LeaveSetting $setting, string $userId, Carbon $fromDate): void
    {
        if (! $setting) {
            return;
        }

        $user = User::find($userId);
        if (! $user) {
            return;
        }

        if ($setting->eligible_gender
            && strcasecmp((string) $user->gender, (string) $setting->eligible_gender) !== 0) {
            throw new \RuntimeException(
                "\"{$setting->type}\" is only available to {$setting->eligible_gender} employees.", 422
            );
        }

        if ($setting->min_service_months) {
            $join = $user->date_of_joining ? Carbon::parse($user->date_of_joining) : null;
            $serviceMonths = $join ? (int) $join->diffInMonths($fromDate) : 0;
            if ($serviceMonths < (int) $setting->min_service_months) {
                throw new \RuntimeException(
                    "\"{$setting->type}\" requires {$setting->min_service_months} months of service.", 422
                );
            }
        }
    }

    /**
     * Attachment gate: types with requires_attachment_days demand a supporting
     * document (e.g. medical certificate) once the request exceeds the threshold.
     *
     * @throws \RuntimeException 422 when a required document is missing
     */
    private function assertAttachmentRequirement(?LeaveSetting $setting, float $days, bool $hasAttachment): void
    {
        $message = app(AttachmentRequirement::class)->leaveMessage($setting, $days);
        if ($message !== null && ! $hasAttachment) {
            throw new AttachmentRejected($message, 'required');
        }
    }

    /**
     * Balance-enforcement gate. Lazily seed configured accruals even when the
     * ledger already has consumption rows, so partial ledgers cannot understate
     * the available balance.
     *
     * @throws \RuntimeException 422 on insufficient balance
     */
    private function assertSufficientBalance(?LeaveSetting $setting, string $userId, int $leaveTypeId, Carbon $fromDate, float $days): void
    {
        if (! $setting || $setting->allow_negative) {
            return;
        }

        $year = (int) $fromDate->year;

        if (config('leave.auto_seed_ledger', true)) {
            app(LeaveAccrualService::class)->seedFor($userId, $year);
        }

        if (! $this->ledger->isTracked($userId, $leaveTypeId, $year)) {
            // Still untracked (type has no accrual policy): enforcement stays
            // dormant, but never silently — surface the exposure.
            Log::warning('Leave balance untracked — enforcement bypassed', [
                'user_id' => $userId, 'leave_type' => $leaveTypeId, 'year' => $year,
            ]);

            return;
        }

        $available = $this->ledger->available($userId, $leaveTypeId, $fromDate);
        if ($days > $available) {
            throw new \RuntimeException('Insufficient leave balance for selected leave type.', 422);
        }
    }

    /**
     * Create a new leave record
     */
    public function createLeave(array $data): Leave
    {
        return DB::transaction(function () use ($data) {
            $fromDate = Carbon::parse($data['fromDate']);
            $toDate = Carbon::parse($data['toDate']);

            $leaveTypeId = LeaveSetting::where('type', $data['leaveType'])->value('id');
            $leaveSetting = LeaveSetting::find($leaveTypeId);

            // Server-side overlap enforcement
            $overlapError = $this->overlapService->getOverlapErrorMessage(
                (string) $data['user_id'], $fromDate, $toDate
            );

            if ($overlapError) {
                throw new \RuntimeException($overlapError, 422);
            }

            // Server-authoritative day-count: working days in range minus weekly-off
            // and holidays, halved for a half-day leave. Client daysCount is ignored.
            $isHalfDay = (bool) ($data['isHalfDay'] ?? false);
            $halfDaySession = $isHalfDay ? ($data['halfDaySession'] ?? 'first_half') : null;
            $serverDays = $this->dayCalculator->compute(
                (string) $data['user_id'], $fromDate, $toDate, $isHalfDay
            );
            if ($serverDays <= 0) {
                throw new \RuntimeException('Selected dates do not include a working day.', 422);
            }

            // Request-time eligibility (gender / minimum service).
            $this->assertEligible($leaveSetting, (string) $data['user_id'], $fromDate);

            // Supporting-document gate (the type's rule), and every staged file must be clear.
            $attachments = app(AttachmentService::class);
            $staged = $attachments->resolve((array) ($data['attachmentTokens'] ?? []), (string) ($data['attachmentActor'] ?? $data['user_id']));
            $this->assertAttachmentRequirement($leaveSetting, $serverDays, $staged->isNotEmpty() || (bool) ($data['hasAttachment'] ?? false));

            // Server-side balance enforcement via the ledger (lazily seeded from the
            // accrual policy when untracked) unless the type allows negative.
            $this->assertSufficientBalance($leaveSetting, (string) $data['user_id'], (int) $leaveTypeId, $fromDate, $serverDays);

            $leave = Leave::create([
                'user_id' => $data['user_id'],
                'leave_type' => $leaveTypeId,
                'from_date' => $fromDate,
                'to_date' => $toDate,
                'no_of_days' => $serverDays,
                'is_half_day' => $isHalfDay,
                'half_day_session' => $halfDaySession,
                'reason' => $data['leaveReason'],
                'status' => 'pending',
            ]);
            if ($staged->isNotEmpty()) {
                $attachments->attach($leave, $staged, (string) ($data['attachmentActor'] ?? $data['user_id']));
            }

            // Check if approval is required or auto-approve is enabled
            if ($leaveSetting && (! $leaveSetting->requires_approval || $leaveSetting->auto_approve)) {
                // Auto-approve the leave
                $leave->update([
                    'status' => 'approved',
                    'approved_at' => now(),
                ]);

                // An approved leave immediately consumes balance.
                $this->postConsumption($leave->fresh());
            } else {
                // Build and submit approval chain
                if (! $this->approvalService->submitForApproval($leave)) {
                    throw new \RuntimeException('Unable to submit leave request for approval.', 500);
                }
            }

            $this->audit->record('create', $leave->id, null, $leave->fresh()->toArray());

            return $leave->fresh(); // Ensure we return the latest data
        });
    }

    /**
     * Update an existing leave record
     */
    public function updateLeave(int $leaveId, array $data): Leave
    {
        return DB::transaction(function () use ($leaveId, $data) {
            $leave = Leave::lockForUpdate()->findOrFail($leaveId);
            $before = $leave->toArray();
            $currentStatus = strtolower((string) $leave->status);

            if (in_array($currentStatus, ['approved', 'rejected', 'declined', 'cancelled'], true)) {
                throw new \RuntimeException('This leave request can no longer be updated.', 422);
            }

            // Parse dates correctly for consistent format
            $fromDate = Carbon::parse($data['fromDate']);
            $toDate = Carbon::parse($data['toDate']);

            // Get leave type ID
            $leaveTypeId = LeaveSetting::where('type', $data['leaveType'])->value('id');
            if (! $leaveTypeId) {
                // Fallback to current leave_type if not found
                $leaveTypeId = $leave->leave_type;
            }

            $leaveSetting = LeaveSetting::find($leaveTypeId);

            // Server-side overlap enforcement for updates
            $overlapError = $this->overlapService->getOverlapErrorMessage(
                (string) $data['user_id'], $fromDate, $toDate, $leaveId
            );

            if ($overlapError) {
                throw new \RuntimeException($overlapError, 422);
            }

            // Server-authoritative day-count (see createLeave).
            $isHalfDay = (bool) ($data['isHalfDay'] ?? false);
            $halfDaySession = $isHalfDay ? ($data['halfDaySession'] ?? 'first_half') : null;
            $serverDays = $this->dayCalculator->compute(
                (string) $data['user_id'], $fromDate, $toDate, $isHalfDay
            );
            if ($serverDays <= 0) {
                throw new \RuntimeException('Selected dates do not include a working day.', 422);
            }

            // Request-time eligibility (gender / minimum service).
            $this->assertEligible($leaveSetting, (string) $data['user_id'], $fromDate);

            // Supporting-document gate (counts the current attachments on the record and any newly staged ones).
            $attachments = app(AttachmentService::class);
            $staged = $attachments->resolve((array) ($data['attachmentTokens'] ?? []), (string) ($data['attachmentActor'] ?? $data['user_id']));
            $have = $leave->currentAttachments()->count();
            if ($have + $staged->count() > (int) config('attachments.limits.max_files')) {
                throw new AttachmentRejected(__('attachments.errors.too_many_files', ['max' => config('attachments.limits.max_files')]), 'too_many_files');
            }
            $this->assertAttachmentRequirement($leaveSetting, $serverDays, $have > 0 || $staged->isNotEmpty() || (bool) ($data['hasAttachment'] ?? false));

            // Server-side balance enforcement via the ledger (lazily seeded when
            // untracked) unless the type allows negative.
            $this->assertSufficientBalance($leaveSetting, (string) $data['user_id'], (int) $leaveTypeId, $fromDate, $serverDays);

            $newStatus = $leaveSetting && (! $leaveSetting->requires_approval || $leaveSetting->auto_approve)
                ? 'approved'
                : 'pending';
            $leave->update([
                'user_id' => $data['user_id'],
                'leave_type' => $leaveTypeId,
                'from_date' => $fromDate,
                'to_date' => $toDate,
                'no_of_days' => $serverDays,
                'is_half_day' => $isHalfDay,
                'half_day_session' => $halfDaySession,
                'reason' => $data['leaveReason'],
                'status' => $newStatus,
                'approved_at' => $newStatus === 'approved' ? now() : null,
                'approval_chain' => $newStatus === 'approved' ? null : $leave->approval_chain,
                'current_approval_level' => $newStatus === 'approved' ? 0 : $leave->current_approval_level,
            ]);

            if ($staged->isNotEmpty()) {
                $attachments->attach($leave, $staged, (string) ($data['attachmentActor'] ?? $data['user_id']));
            }

            // Re-post consumption for the new amount if the leave is (still) approved.
            if ($newStatus === 'approved') {
                $this->postConsumption($leave->fresh());
            } elseif ($newStatus === 'pending') {
                if (! $this->approvalService->submitForApproval($leave->fresh())) {
                    throw new \RuntimeException('Unable to resubmit leave request for approval.', 500);
                }
            }

            $this->audit->record('update', $leave->id, $before, $leave->fresh()->toArray());

            return $leave->fresh(); // Ensure we return the latest data with relationships
        });
    }

    /**
     * Pure persistence helper: set a leave's status column and keep the ledger +
     * audit trail in step. It owns NO decision-level side effects — no approval
     * chain advancement, no employee notification, no realtime signal. All
     * approval/rejection/status decisions now flow through
     * {@see LeaveApprovalService} (approve / reject / overrideStatus), which is the
     * single place those side effects fire. This method is intentionally kept as a
     * low-level primitive and is NOT on the approve/reject decision path.
     */
    public function updateLeaveStatus(int $leaveId, string $status, string $approvedBy): array
    {
        return DB::transaction(function () use ($leaveId, $status, $approvedBy) {
            $leave = Leave::lockForUpdate()->findOrFail($leaveId);
            $before = $leave->toArray();

            $normalized = strtolower((string) $status);

            if ($leave->status !== $normalized) {
                $wasApproved = $leave->status === 'approved';

                $leave->update([
                    'status' => $normalized,
                    'approved_by' => $approvedBy,
                ]);

                // Ledger: approving consumes; leaving an approved state reverses.
                if ($normalized === 'approved') {
                    $this->postConsumption($leave->fresh());
                } elseif ($wasApproved) {
                    $this->ledger->reverseConsumption($leaveId, "status -> {$normalized}");
                }

                $this->audit->record('status_change', $leave->id, $before, $leave->fresh()->toArray(), "status -> {$normalized}");

                return [
                    'success' => true,
                    'updated' => true,
                    'message' => 'Leave application status updated to '.$normalized,
                ];
            }

            return [
                'success' => false,
                'updated' => false,
                'message' => 'Leave status remains unchanged.',
            ];
        });
    }

    /**
     * Cancel a leave request (employee-initiated withdrawal or admin cancel).
     *
     * Rules:
     *  - only the owner or a user with leaves.approve / leaves.manage may cancel;
     *  - pending leave: cancellable any time;
     *  - approved leave: owner may withdraw only BEFORE it starts; an
     *    approver/manager may cancel any approved leave (full reversal);
     *  - rejected/cancelled leave: nothing to cancel.
     *
     * @throws \RuntimeException 403|422
     */
    public function cancelLeave(int $leaveId, User $actor, ?string $reason = null): Leave
    {
        return DB::transaction(function () use ($leaveId, $actor, $reason) {
            $leave = Leave::lockForUpdate()->findOrFail($leaveId);
            $before = $leave->toArray();

            $isOwner = (string) $leave->user_id === (string) $actor->id;
            // An approver may cancel only the leaves of people inside their scope (never another department's).
            $isManager = ($actor->can('leaves.approve') || $actor->can('leaves.manage'))
                && app(DepartmentScope::class)->canActOn($actor, (string) $leave->user_id, allowSelf: true);

            if (! $isOwner && ! $isManager) {
                throw new \RuntimeException('You are not authorized to cancel this leave request.', 403);
            }

            $status = strtolower((string) $leave->status);

            if (in_array($status, ['cancelled', 'rejected', 'declined'], true)) {
                throw new \RuntimeException('This leave request can no longer be cancelled.', 422);
            }

            if ($status === 'approved' && ! $isManager
                && Carbon::parse($leave->from_date)->startOfDay()->lte(now()->startOfDay())) {
                throw new \RuntimeException(
                    'An approved leave that has already started can only be cancelled by an approver.', 422
                );
            }

            $wasApproved = $status === 'approved';

            $leave->update([
                'status' => 'cancelled',
                'cancelled_at' => now(),
                'cancelled_by' => $actor->id,
            ]);

            // Cancelling an approved leave frees the consumed balance.
            if ($wasApproved) {
                $this->ledger->reverseConsumption($leaveId, $reason ?? 'Leave cancelled');
            }

            $this->audit->record('cancel', $leaveId, $before, $leave->fresh()->toArray(), $reason);

            return $leave->fresh();
        });
    }

    /**
     * Delete a leave record
     */
    public function deleteLeave(int $leaveId): bool
    {
        return DB::transaction(function () use ($leaveId) {
            $leave = Leave::lockForUpdate()->findOrFail($leaveId);
            $before = $leave->toArray();

            if (strtolower((string) $leave->status) === 'approved') {
                throw new \RuntimeException(
                    'Approved leave cannot be deleted. Cancel it through the leave cancellation workflow.', 422
                );
            }

            $deleted = $leave->delete();

            $this->audit->record('delete', $leaveId, $before, null);

            return $deleted;
        });
    }

    /**
     * Find leave by ID
     */
    public function findLeave(int $leaveId): Leave
    {
        return Leave::findOrFail($leaveId);
    }
}
