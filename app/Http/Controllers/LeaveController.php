<?php

namespace App\Http\Controllers;

use App\Exports\LeaveSummaryExport;
use App\Http\Resources\LeaveResource;
use App\Http\Resources\LeaveResourceCollection;
use App\Models\HRM\Department;
use App\Models\HRM\Leave;
use App\Models\HRM\LeaveSetting;
use App\Models\User;
use App\Services\Access\DepartmentScope;
use App\Services\Attachments\AttachmentAccess;
use App\Services\Attachments\AttachmentService;
use App\Services\Leave\LeaveApprovalService;
use App\Services\Leave\LeaveCrudService;
use App\Services\Leave\LeaveOverlapService;
use App\Services\Leave\LeaveQueryService;
use App\Services\Leave\LeaveSummaryService;
use App\Services\Leave\LeaveValidationService;
use App\Services\Realtime\RealtimeSignal;
use App\Traits\HandlesApiExceptions;
use Barryvdh\DomPDF\Facade\Pdf as PDF;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class LeaveController extends Controller
{
    use HandlesApiExceptions;

    protected LeaveValidationService $validationService;

    protected LeaveOverlapService $overlapService;

    protected LeaveCrudService $crudService;

    protected LeaveQueryService $queryService;

    protected LeaveSummaryService $summaryService;

    protected LeaveApprovalService $approvalService;

    public function __construct(
        LeaveValidationService $validationService,
        LeaveOverlapService $overlapService,
        LeaveCrudService $crudService,
        LeaveQueryService $queryService,
        LeaveSummaryService $summaryService,
        LeaveApprovalService $approvalService
    ) {
        $this->validationService = $validationService;
        $this->overlapService = $overlapService;
        $this->crudService = $crudService;
        $this->queryService = $queryService;
        $this->summaryService = $summaryService;
        $this->approvalService = $approvalService;
    }

    public function index1(): Response
    {
        return Inertia::render('LeavesEmployee', [
            'title' => 'Leaves',
            'allUsers' => $this->scope()->applyToUsers(User::select('employee_id as id', 'employee_id', 'name', 'department_id', 'designation_id')->with('roles:id,name'), $this->actor())->get(),

        ]);
    }

    public function index2(): Response
    {
        return Inertia::render('LeavesAdmin', [
            'title' => 'Leaves',
            'allUsers' => $this->scope()->applyToUsers(User::select('employee_id as id', 'employee_id', 'name', 'department_id', 'designation_id')->with('roles:id,name'), $this->actor())->get(),
        ]);
    }

    public function paginate(Request $request): JsonResponse
    {
        try {
            $leaveData = $this->queryService->getLeaveRecords($request);

            // Debug log the structure returned by LeaveQueryService
            Log::info('LeaveController - leaveData structure:', [
                'leavesData_keys' => array_keys($leaveData['leavesData'] ?? []),
                'publicHolidays_count' => count($leaveData['leavesData']['publicHolidays'] ?? []),
                'publicHolidays_sample' => array_slice($leaveData['leavesData']['publicHolidays'] ?? [], 0, 3),
            ]);

            $response = [
                'leaves' => new LeaveResourceCollection($leaveData['leaveRecords']),
                'leavesData' => $leaveData['leavesData'],
                'departments' => $this->scope()->applyToDepartments(Department::query(), $this->actor())->get(['id', 'name']),
                'success' => true,
            ];

            // Add message if provided by the service
            if (isset($leaveData['message'])) {
                $response['message'] = $leaveData['message'];
            }

            return response()->json($response, 200);
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'error' => 'An error occurred while retrieving leave data.',
                'details' => $this->safeExceptionMessage($e, 'Internal server error'),
            ], 500);
        }
    }

    public function stats(Request $request): JsonResponse
    {
        try {
            $stats = $this->queryService->getLeaveStatistics($request);
            $balances = $this->queryService->getLeaveBalancesForDashboard($request);

            return response()->json([
                'stats' => $stats,
                'balances' => $balances,
            ]);
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'error' => 'An error occurred while retrieving leave data.',
                'details' => $this->safeExceptionMessage($e),
            ], 500);
        }
    }

    public function create(Request $request): JsonResponse
    {
        $validator = $this->validationService->validateLeaveRequest($request);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
                'message' => 'Validation failed',
            ], 422);
        }

        try {
            $fromDate = Carbon::parse($request->input('fromDate'));
            $toDate = Carbon::parse($request->input('toDate'));

            // Build safe data array — never trust $request->all()
            $isLeaveManager = Auth::user()->can('leaves.approve')
                || Auth::user()->can('leaves.manage')
                || Auth::user()->hasAnyRole(['Super Administrator', 'Super Admin', 'Administrator', 'Admin', 'HR Manager']);

            $requestedUserId = $request->input('user_id');
            if ($requestedUserId && $requestedUserId != Auth::id() && ! $isLeaveManager) {
                $data['user_id'] = Auth::id();
            } else {
                $data['user_id'] = $requestedUserId ?? Auth::id();
            }
            $data['leaveType'] = $request->input('leaveType');
            $data['fromDate'] = $request->input('fromDate');
            $data['toDate'] = $request->input('toDate');
            $data['daysCount'] = $request->input('daysCount');
            $leaveReason = trim((string) $request->input('leaveReason'));
            $data['leaveReason'] = $leaveReason !== '' ? $leaveReason : 'Leave application';
            $data['month'] = $request->input('month');
            $data['isHalfDay'] = $request->boolean('isHalfDay');
            $data['halfDaySession'] = $request->input('halfDaySession');

            $data['attachmentTokens'] = $this->collectAttachmentTokens($request);
            $data['attachmentActor'] = (string) Auth::id();

            $userId = $data['user_id'];

            // Check for overlapping leaves
            $overlapError = $this->overlapService->getOverlapErrorMessage($userId, $fromDate, $toDate);
            if ($overlapError) {
                return response()->json([
                    'success' => false,
                    'error' => $overlapError,
                    'message' => 'Leave dates overlap with an existing leave request',
                ], 422);
            }

            // Create new leave (use sanitized data)
            $newLeave = $this->crudService->createLeave($data);

            // Get updated leave records safely
            try {
                $leaveData = $this->queryService->getLeaveRecords($request);
            } catch (\Throwable $th) {
                Log::warning('LeaveController create: failed to fetch updated leaveRecords after creation', ['error' => $th->getMessage()]);
                $leaveData = [
                    'leaveRecords' => new LengthAwarePaginator([], 0, 20),
                    'leavesData' => [
                        'leaveTypes' => LeaveSetting::all(),
                        'leaveCountsByUser' => [],
                        'publicHolidays' => [],
                    ],
                ];
            }

            // Realtime: a new application lights up the approver queue live.
            app(RealtimeSignal::class)->touch('leave', 'all', $userId, 'apply');

            // Non-blocking advisory: teammates already on leave in this range.
            $teamWarnings = $this->overlapService->teamConflictWarnings($userId, $fromDate, $toDate);

            return response()->json([
                'success' => true,
                'message' => 'Leave application submitted successfully',
                'warnings' => $teamWarnings,
                'leave' => array_merge(
                    (new LeaveResource($newLeave->load('employee')))->toArray($request),
                    [
                        'month' => is_string($newLeave->from_date)
                            ? date('F', strtotime($newLeave->from_date))
                            : $newLeave->from_date->format('F'),
                        'year' => is_string($newLeave->from_date)
                            ? date('Y', strtotime($newLeave->from_date))
                            : $newLeave->from_date->year,
                        'leave_type' => LeaveSetting::find($newLeave->leave_type)?->type,
                    ]
                ),
                'leaves' => new LeaveResourceCollection($leaveData['leaveRecords']),
                'leavesData' => $leaveData['leavesData'],
                'departments' => $this->scope()->applyToDepartments(Department::query(), $this->actor())->get(['id', 'name']),
            ], 201);
        } catch (\Throwable $e) {
            $status = ($e->getCode() >= 400 && $e->getCode() < 500) ? (int) $e->getCode() : 500;
            if ($status === 500) {
                report($e);
            }

            return response()->json([
                'success' => false,
                'error' => $e->getMessage() ?: 'An error occurred while creating leave request.',
                'message' => $e->getMessage() ?: 'An error occurred while creating leave request.',
                'details' => $this->safeExceptionMessage($e, 'Internal server error'),
            ], $status);
        }
    }

    public function update(Request $request): JsonResponse
    {
        try {
            $leaveId = $request->input('id');
            $existing = Leave::findOrFail($leaveId);
            $actor = $this->actor();
            $isOwner = (string) $existing->user_id === (string) $actor->id;

            $isLeaveManager = $actor->can('leaves.approve')
                || $actor->can('leaves.manage')
                || $actor->hasAnyRole(['Super Administrator', 'Super Admin', 'Administrator', 'Admin', 'HR Manager']);

            if (! $isOwner && (! $isLeaveManager || ! $this->scope()->canActOn($actor, (string) $existing->user_id))) {
                return response()->json(['error' => 'Unauthorized to update this leave'], 403);
            }

            if (in_array(strtolower((string) $existing->status), ['approved', 'rejected', 'declined', 'cancelled'], true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'This leave request can no longer be updated. Cancel it and submit a new request.',
                ], 422);
            }

            // The employee attached to an existing request is immutable; client-supplied
            // user_id must not transfer ownership or change the validation target.
            $request->merge([
                'user_id' => $existing->user_id,
                'status' => null,
            ]);
            $this->validationService->validateLeaveRequest($request)->validate();

            $leaveReason = trim((string) $request->input('leaveReason', $existing->reason));
            $safeData = [
                'user_id' => $existing->user_id,
                'leaveType' => $request->input('leaveType'),
                'fromDate' => $request->input('fromDate'),
                'toDate' => $request->input('toDate'),
                'daysCount' => $request->input('daysCount'),
                'leaveReason' => $leaveReason !== '' ? $leaveReason : ($existing->reason ?: 'Leave application'),
                'month' => $request->input('month'),
                'isHalfDay' => $request->boolean('isHalfDay'),
                'halfDaySession' => $request->input('halfDaySession'),
            ];

            $safeData['attachmentTokens'] = $this->collectAttachmentTokens($request);
            $safeData['attachmentActor'] = (string) Auth::id();

            $fromDate = Carbon::parse($safeData['fromDate'] ?? $existing->from_date);
            $toDate = Carbon::parse($safeData['toDate'] ?? $existing->to_date);
            $overlapError = $this->overlapService->getOverlapErrorMessage(
                $safeData['user_id'], $fromDate, $toDate, $leaveId
            );

            if ($overlapError) {
                return response()->json([
                    'success' => false,
                    'error' => $overlapError,
                    'message' => 'Leave dates overlap with an existing leave request',
                ], 422);
            }

            $updatedLeave = $this->crudService->updateLeave($leaveId, $safeData);

            // Get updated leave records using the same service as paginate method
            $leaveData = $this->queryService->getLeaveRecords($request);

            app(RealtimeSignal::class)->touch('leave', 'all', $safeData['user_id'], 'update');

            return response()->json([
                'success' => true,
                'message' => 'Leave application updated successfully',
                'leave' => array_merge(
                    (new LeaveResource($updatedLeave->load('employee')))->toArray($request),
                    [
                        'month' => is_string($updatedLeave->from_date)
                            ? date('F', strtotime($updatedLeave->from_date))
                            : $updatedLeave->from_date->format('F'),
                        'year' => is_string($updatedLeave->from_date)
                            ? date('Y', strtotime($updatedLeave->from_date))
                            : $updatedLeave->from_date->year,
                        'leave_type' => LeaveSetting::find($updatedLeave->leave_type)?->type,
                    ]
                ),
                'leaves' => new LeaveResourceCollection($leaveData['leaveRecords']),
                'leavesData' => $leaveData['leavesData'],
                'departments' => $this->scope()->applyToDepartments(Department::query(), $this->actor())->get(['id', 'name']),
            ], 200);
        } catch (ValidationException|ModelNotFoundException|AuthorizationException|HttpExceptionInterface $e) {
            // A refused or invalid request answers 4xx — never a generic 500.
            throw $e;
        } catch (\RuntimeException $e) {
            $status = in_array($e->getCode(), [403, 422], true) ? (int) $e->getCode() : 500;
            if ($status === 500) {
                report($e);
            }

            return response()->json([
                'success' => false,
                'error' => $e->getMessage() ?: 'An error occurred while updating the leave.',
                'message' => $e->getMessage() ?: 'An error occurred while updating the leave.',
            ], $status);
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'error' => 'An error occurred while updating the leave.',
                'details' => $this->safeExceptionMessage($e),
            ], 500);
        }
    }

    public function updateStatus(Request $request)
    {
        // Only approvers may change status
        $canChangeStatus = Auth::user()->can('leaves.approve')
            || Auth::user()->can('leaves.manage')
            || Auth::user()->hasAnyRole(['Super Administrator', 'Super Admin', 'Administrator', 'Admin', 'HR Manager']);

        if (! $canChangeStatus) {
            return response()->json(['error' => 'Unauthorized to change leave status'], 403);
        }

        $leave = Leave::findOrFail($request->input('id'));

        // Route through the single pipeline: approve/reject run the chain (with
        // override for an admin), cancel/reopen are override-only. The service
        // owns the notification + realtime signal.
        $result = $this->approvalService->overrideStatus(
            $leave,
            Auth::user(),
            (string) $request->input('status'),
            $request->input('reason') ?: $request->input('comments')
        );

        return response()->json(['message' => $result['message']], ($result['success'] ?? false) ? 200 : 403);
    }

    /**
     * The staged documents (attachment_tokens[]) plus any files sent directly (attachments[]), which go through the same
     * pipeline (private disk, re-encoded, clarity-checked). An unclear file is rejected with the specific guidance.
     *
     * @return list<string>
     */
    private function collectAttachmentTokens(Request $request): array
    {
        $request->validate([
            'attachment_tokens' => 'nullable|array|max:'.config('attachments.limits.max_files'),
            'attachment_tokens.*' => 'string',
            'attachments' => 'nullable|array|max:'.config('attachments.limits.max_files'),
            'attachments.*' => 'file',
        ]);
        $tokens = (array) $request->input('attachment_tokens', []);
        foreach ((array) $request->file('attachments', []) as $file) {
            $tokens[] = app(AttachmentService::class)->stageUpload($file, (string) Auth::id())->token;
        }

        return $tokens;
    }

    /**
     * Stream a leave attachment. Owner, approvers, and leave managers only.
     */
    public function downloadAttachment($id, $mediaId)
    {
        $leave = Leave::findOrFail($id);

        abort_unless(app(AttachmentAccess::class)->canView(Auth::user(), $leave), 403, 'Unauthorized to view this attachment.');

        $media = $leave->getMedia('attachments')->firstWhere('id', (int) $mediaId);
        abort_unless($media, 404);

        return redirect(app(AttachmentAccess::class)->link($media, false, 5));
    }

    /**
     * Remove a leave attachment. Owner (while pending) or leave managers.
     */
    public function deleteAttachment($id, $mediaId): JsonResponse
    {
        $leave = Leave::findOrFail($id);

        $isOwner = $leave->user_id === Auth::id();
        $isManager = Auth::user()->can('leaves.approve') || Auth::user()->can('leaves.manage');

        if (! ($isManager || ($isOwner && strtolower((string) $leave->status) === 'pending'))) {
            return response()->json(['success' => false, 'message' => 'Unauthorized to remove this attachment.'], 403);
        }

        $media = $leave->getMedia('attachments')->firstWhere('id', (int) $mediaId);
        if (! $media) {
            return response()->json(['success' => false, 'message' => 'Attachment not found.'], 404);
        }

        // Documents are never deleted (they are part of the record): the file is retired and shows only in history.
        $media->setCustomProperty('superseded_at', now()->toIso8601String());
        $media->save();

        return response()->json(['success' => true, 'message' => 'Attachment removed.']);
    }

    /**
     * Cancel (withdraw) a leave request. Owner may cancel pending leave any
     * time and approved leave before it starts; approvers/managers may cancel
     * any active leave. Approved cancellations reverse the ledger consumption.
     */
    public function cancelLeave(Request $request, $id): JsonResponse
    {
        try {
            $leave = $this->crudService->cancelLeave((int) $id, Auth::user(), $request->input('reason'));

            app(RealtimeSignal::class)->touch('leave', 'all', $leave->user_id, 'cancel');

            return response()->json([
                'success' => true,
                'message' => 'Leave request cancelled successfully.',
                'leave' => new LeaveResource($leave->load('employee')),
            ]);
        } catch (\RuntimeException $e) {
            $code = in_array($e->getCode(), [403, 422], true) ? $e->getCode() : 422;

            return response()->json(['success' => false, 'message' => $e->getMessage()], $code);
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'error' => 'An error occurred while cancelling the leave.',
                'details' => $this->safeExceptionMessage($e),
            ], 500);
        }
    }

    public function delete(Request $request): JsonResponse
    {
        try {
            $this->validationService->validateDeleteRequest($request);
            $leaveId = $request->input('id');
            $existing = Leave::findOrFail($leaveId);
            $actor = $this->actor();
            $isOwner = (string) $existing->user_id === (string) $actor->id;
            $isLeaveManager = $actor->can('leaves.approve')
                || $actor->can('leaves.manage')
                || $actor->hasAnyRole(['Super Administrator', 'Super Admin', 'Administrator', 'Admin', 'HR Manager']);

            if (! $isOwner && (! $isLeaveManager || ! $this->scope()->canActOn($actor, (string) $existing->user_id))) {
                return response()->json(['error' => 'Unauthorized to delete this leave'], 403);
            }

            if (strtolower((string) $existing->status) === 'approved') {
                return response()->json([
                    'success' => false,
                    'message' => 'Approved leave cannot be deleted. Cancel it through the leave cancellation workflow.',
                ], 422);
            }

            $this->crudService->deleteLeave($leaveId);

            $leaveData = $this->queryService->getLeaveRecords($request);

            return response()->json([
                'success' => true,
                'message' => 'Leave application deleted successfully',
                'leaves' => new LeaveResourceCollection($leaveData['leaveRecords']),
                'leavesData' => $leaveData['leavesData'],
                'departments' => $this->scope()->applyToDepartments(Department::query(), $this->actor())->get(['id', 'name']),
            ]);
        } catch (ValidationException|ModelNotFoundException|AuthorizationException|HttpExceptionInterface $e) {
            // A refused or invalid request answers 4xx — never a generic 500.
            throw $e;
        } catch (\RuntimeException $e) {
            $status = in_array($e->getCode(), [403, 422], true) ? (int) $e->getCode() : 500;
            if ($status === 500) {
                report($e);
            }

            return response()->json([
                'success' => false,
                'error' => $e->getMessage() ?: 'An error occurred while deleting the leave.',
                'message' => $e->getMessage() ?: 'An error occurred while deleting the leave.',
            ], $status);
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'error' => 'An error occurred while deleting the leave.',
                'details' => $this->safeExceptionMessage($e),
            ], 500);
        }
    }

    public function leaveSummary(Request $request)
    {
        $filters = [
            'year' => $request->input('year', now()->year),
            'department_id' => $request->input('department_id'),
            'employee_id' => $request->input('employee_id'),
            'status' => $request->input('status'),
            'leave_type' => $request->input('leave_type'),
        ];

        $summaryData = $this->summaryService->generateLeaveSummary($filters, $this->actor());

        return Inertia::render('LeaveSummary', [
            'title' => 'Leave Summary',
            'summaryData' => $summaryData,
        ]);
    }

    public function getSummaryData(?Request $request = null): array
    {
        $filters = [
            'year' => $request?->integer('summary_year', now()->year) ?? now()->year,
            'department_id' => $request?->input('summary_dept') ?: null,
            'employee_id' => null,
            'status' => null,
            'leave_type' => null,
        ];

        return $this->summaryService->generateLeaveSummary($filters, $this->actor());
    }

    public function bulkApprove(Request $request): JsonResponse
    {
        try {
            $request->validate([
                'leave_ids' => 'required|array',
                'leave_ids.*' => 'integer|exists:leaves,id',
            ]);

            if (! Auth::user()->can('leaves.approve') && ! Auth::user()->can('leaves.manage')) {
                return response()->json(['error' => 'Unauthorized to bulk approve leaves'], 403);
            }

            $approver = Auth::user();
            $force = $this->approvalService->canOverride($approver);
            $leaveIds = $request->input('leave_ids');
            $updatedCount = 0;

            // Delegate every decision to the single approval pipeline. It advances
            // a manager's own-queue leaves level by level, finalizes via override
            // for a leaves.manage admin, and owns the per-leave notification +
            // realtime signal — no controller-side status writes or signals.
            foreach ($leaveIds as $leaveId) {
                $leave = Leave::with(['employee', 'leaveSetting'])->find($leaveId);
                if (! $leave) {
                    continue;
                }

                $result = $this->approvalService->approve($leave, $approver, null, ['force' => $force]);
                if ($result['success'] ?? false) {
                    $updatedCount++;
                }
            }

            return response()->json([
                'message' => "{$updatedCount} leave(s) approved successfully",
                'updated_count' => $updatedCount,
                'total_requested' => count($leaveIds),
            ]);
        } catch (ValidationException|ModelNotFoundException|AuthorizationException|HttpExceptionInterface $e) {
            // A refused or invalid request answers 4xx — never a generic 500.
            throw $e;
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'error' => 'An error occurred while approving leaves.',
                'details' => $this->safeExceptionMessage($e),
            ], 500);
        }
    }

    public function bulkReject(Request $request): JsonResponse
    {
        try {
            $request->validate([
                'leave_ids' => 'required|array',
                'leave_ids.*' => 'integer|exists:leaves,id',
            ]);

            if (! Auth::user()->can('leaves.approve') && ! Auth::user()->can('leaves.manage')) {
                return response()->json(['error' => 'Unauthorized to bulk reject leaves'], 403);
            }

            $approver = Auth::user();
            $force = $this->approvalService->canOverride($approver);
            $reason = $request->input('reason') ?: 'Rejected by an administrator.';
            $leaveIds = $request->input('leave_ids');
            $updatedCount = 0;

            // Single rejection pipeline per leave; the service notifies the
            // employee and emits the realtime signal exactly once per decision.
            foreach ($leaveIds as $leaveId) {
                $leave = Leave::with(['employee', 'leaveSetting'])->find($leaveId);
                if (! $leave) {
                    continue;
                }

                $result = $this->approvalService->reject($leave, $approver, $reason, ['force' => $force]);
                if ($result['success'] ?? false) {
                    $updatedCount++;
                }
            }

            return response()->json([
                'message' => "{$updatedCount} leave(s) rejected successfully",
                'updated_count' => $updatedCount,
                'total_requested' => count($leaveIds),
            ]);
        } catch (ValidationException|ModelNotFoundException|AuthorizationException|HttpExceptionInterface $e) {
            // A refused or invalid request answers 4xx — never a generic 500.
            throw $e;
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'error' => 'An error occurred while rejecting leaves.',
                'details' => $this->safeExceptionMessage($e),
            ], 500);
        }
    }

    /**
     * Bulk update leave status to any valid target status.
     * Supports: approved, declined, pending, new
     */
    public function bulkStatusUpdate(Request $request): JsonResponse
    {
        try {
            $request->validate([
                'leave_ids' => 'required|array|min:1',
                'leave_ids.*' => 'integer|exists:leaves,id',
                'status' => 'required|string|in:approved,rejected,pending,cancelled',
            ]);

            if (! Auth::user()->can('leaves.approve') && ! Auth::user()->can('leaves.manage')) {
                return response()->json(['error' => 'Unauthorized to bulk update leave status'], 403);
            }

            $actor = Auth::user();
            $leaveIds = $request->input('leave_ids');
            $targetStatus = $request->input('status');
            $reason = $request->input('reason') ?: $request->input('comments');
            $updatedCount = 0;
            $skippedCount = 0;

            // Every status change flows through the single pipeline so chain,
            // ledger, notification and realtime stay consistent — no direct
            // status writes that would desync a manager's pending queue.
            foreach ($leaveIds as $leaveId) {
                $leave = Leave::with(['employee', 'leaveSetting'])->find($leaveId);
                if (! $leave) {
                    $skippedCount++;

                    continue;
                }

                $result = $this->approvalService->overrideStatus($leave, $actor, $targetStatus, $reason);
                if ($result['updated'] ?? false) {
                    $updatedCount++;
                } else {
                    $skippedCount++;
                }
            }

            $statusLabel = ucfirst($targetStatus);

            return response()->json([
                'success' => true,
                'message' => "{$updatedCount} leave(s) {$statusLabel} successfully".
                    ($skippedCount > 0 ? " ({$skippedCount} skipped — already {$statusLabel})" : ''),
                'updated_count' => $updatedCount,
                'skipped_count' => $skippedCount,
                'total_requested' => count($leaveIds),
                'target_status' => $targetStatus,
            ]);
        } catch (ValidationException|ModelNotFoundException|AuthorizationException|HttpExceptionInterface $e) {
            // A refused or invalid request answers 4xx — never a generic 500.
            throw $e;
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'error' => 'An error occurred while updating leave statuses.',
                'details' => $this->safeExceptionMessage($e),
            ], 500);
        }
    }

    public function exportExcel(Request $request)
    {
        try {
            $filters = [
                'year' => $request->input('year', now()->year),
                'department_id' => $request->input('department_id'),
                'employee_id' => $request->input('employee_id'),
                'status' => $request->input('status'),
                'leave_type' => $request->input('leave_type'),
            ];

            return Excel::download(
                new LeaveSummaryExport($filters, $this->actor()),
                'Leave_Summary_'.($filters['year'] ?? now()->year).'.xlsx'
            );
        } catch (\Exception $e) {
            return response()->json([
                'error' => 'Excel export failed.',
                'details' => $this->safeExceptionMessage($e, 'Export failed.'),
            ], 500);
        }
    }

    public function exportPdf(Request $request)
    {
        try {
            $filters = [
                'year' => $request->input('year', now()->year),
                'department_id' => $request->input('department_id'),
                'employee_id' => $request->input('employee_id'),
                'status' => $request->input('status'),
                'leave_type' => $request->input('leave_type'),
            ];

            $summaryData = $this->summaryService->generateLeaveSummary($filters, $this->actor());

            $pdf = PDF::loadView('leave_summary_pdf', [
                'title' => 'Leave Summary - '.($filters['year'] ?? now()->year),
                'generatedOn' => now()->format('F d, Y h:i A'),
                'summaryData' => $summaryData,
                'filters' => $filters,
            ])->setPaper('a4', 'landscape');

            return $pdf->download('Leave_Summary_'.($filters['year'] ?? now()->year).'.pdf');
        } catch (\Exception $e) {
            return response()->json([
                'error' => 'PDF export failed.',
                'details' => $this->safeExceptionMessage($e, 'Export failed.'),
            ], 500);
        }
    }

    /**
     * Approve leave request at current approval level
     */
    public function approveLeave(Request $request, $id)
    {
        try {
            $leave = Leave::findOrFail($id);
            $approver = Auth::user();
            $comments = $request->input('comments');

            // Delegate to the single approval pipeline. An admin acting outside
            // the chain finalizes via override; a manager advances level by level.
            // The service owns the notification + realtime signal (fired once).
            $result = $this->approvalService->approve(
                $leave, $approver, $comments, ['force' => $this->approvalService->canOverride($approver)]
            );

            if ($result['success']) {
                return response()->json($result, 200);
            }

            return response()->json($result, 403);
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'An error occurred while approving the leave.',
            ], 500);
        }
    }

    /**
     * Reject leave request
     */
    public function rejectLeave(Request $request, $id)
    {
        try {
            $request->validate([
                'reason' => 'required|string|min:10',
            ]);

            $leave = Leave::findOrFail($id);
            $approver = Auth::user();
            $reason = $request->input('reason');

            // Single rejection pipeline; admins may reject outside the chain via
            // override. Notification + realtime signal are emitted by the service.
            $result = $this->approvalService->reject(
                $leave, $approver, $reason, ['force' => $this->approvalService->canOverride($approver)]
            );

            if ($result['success']) {
                return response()->json($result, 200);
            }

            return response()->json($result, 403);
        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'An error occurred while rejecting the leave.',
            ], 500);
        }
    }

    /**
     * Get pending approvals for current user
     */
    public function pendingApprovals()
    {
        try {
            $user = Auth::user();
            $pendingLeaves = $this->approvalService->getPendingApprovalsForUser($user);
            $stats = $this->approvalService->getApprovalStats($user);

            return response()->json([
                'success' => true,
                'pending_leaves' => $pendingLeaves,
                'stats' => $stats,
            ], 200);
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'An error occurred while fetching pending approvals.',
            ], 500);
        }
    }

    /**
     * Get leave analytics data
     */
    public function getAnalytics(Request $request)
    {
        try {
            $year = $request->input('year', now()->year);
            $departmentId = $request->input('department_id');

            $analytics = [
                'monthly_trends' => $this->getMonthlyTrends($year, $departmentId),
                'department_comparison' => $this->getDepartmentComparison($year),
                'leave_type_distribution' => $this->getLeaveTypeDistribution($year, $departmentId),
                'absenteeism_rate' => $this->getAbsenteeismRate($year, $departmentId),
                'peak_periods' => $this->getPeakPeriods($year, $departmentId),
                'top_leave_takers' => $this->getTopLeaveTakers($year, $departmentId),
            ];

            return response()->json([
                'success' => true,
                'analytics' => $analytics,
            ], 200);
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'An error occurred while fetching analytics.',
            ], 500);
        }
    }

    private function scope(): DepartmentScope
    {
        return app(DepartmentScope::class);
    }

    private function actor(): User
    {
        return Auth::user();
    }

    /** Leaves of employees the acting user may see (global roles: every leave). */
    private function scopedLeaveQuery(): Builder
    {
        return $this->scope()->applyToEmployeeOwned(Leave::query(), $this->actor(), 'leaves.user_id');
    }

    /**
     * Get monthly leave trends
     */
    protected function getMonthlyTrends($year, $departmentId = null)
    {
        $query = $this->scopedLeaveQuery()->whereYear('from_date', $year);

        if ($departmentId) {
            $query->whereHas('user', function ($q) use ($departmentId) {
                $q->where('department_id', $departmentId);
            });
        }

        return collect(range(1, 12))->map(function ($month) use ($query) {
            $monthQuery = clone $query;

            return [
                'month' => Carbon::create(null, $month)->format('M'),
                'leaves_taken' => $monthQuery->whereMonth('from_date', $month)
                    ->where('status', 'approved')
                    ->sum('no_of_days'),
                'leaves_approved' => $monthQuery->whereMonth('from_date', $month)
                    ->where('status', 'approved')
                    ->count(),
            ];
        });
    }

    /**
     * Get department comparison
     */
    protected function getDepartmentComparison($year)
    {
        $departments = Department::query();
        if (! $this->scope()->isGlobal($this->actor())) {
            $departments->whereIn('id', $this->scope()->managedDepartmentIds($this->actor()));
        }

        return $departments->withCount(['users as average_days' => function ($query) use ($year) {
            $query->join('leaves', 'users.employee_id', '=', 'leaves.user_id')
                ->whereYear('leaves.from_date', $year)
                ->where('leaves.status', 'approved')
                ->select(DB::raw('AVG(leaves.no_of_days)'));
        }])
            ->having('average_days', '>', 0)
            ->get()
            ->map(function ($dept) {
                return [
                    'department' => $dept->name,
                    'average_days' => round($dept->average_days ?? 0, 2),
                ];
            });
    }

    /**
     * Get leave type distribution
     */
    protected function getLeaveTypeDistribution($year, $departmentId = null)
    {
        $query = $this->scopedLeaveQuery()->whereYear('from_date', $year)
            ->where('status', 'approved');

        if ($departmentId) {
            $query->whereHas('user', function ($q) use ($departmentId) {
                $q->where('department_id', $departmentId);
            });
        }

        return $query->join('leave_settings', 'leaves.leave_type', '=', 'leave_settings.id')
            ->select('leave_settings.type', DB::raw('count(*) as count'))
            ->groupBy('leave_settings.type')
            ->get()
            ->map(function ($item) {
                return [
                    'type' => $item->type,
                    'count' => $item->count,
                ];
            });
    }

    /**
     * Get absenteeism rate
     */
    protected function getAbsenteeismRate($year, $departmentId = null)
    {
        $workingDays = 260; // Approximate working days in a year

        $query = $this->scopedLeaveQuery()->whereYear('from_date', $year)
            ->where('status', 'approved');

        if ($departmentId) {
            $query->whereHas('user', function ($q) use ($departmentId) {
                $q->where('department_id', $departmentId);
            });
        }

        $totalLeaveDays = $query->sum('no_of_days');
        $employeeCount = $this->scope()->applyToUsers(User::query(), $this->actor())
            ->when($departmentId, function ($q) use ($departmentId) {
                $q->where('department_id', $departmentId);
            })->count();

        if ($employeeCount === 0) {
            return 0;
        }

        return ($totalLeaveDays / ($employeeCount * $workingDays)) * 100;
    }

    /**
     * Get peak leave periods
     */
    protected function getPeakPeriods($year, $departmentId = null)
    {
        $query = $this->scopedLeaveQuery()->whereYear('from_date', $year)
            ->where('status', 'approved');

        if ($departmentId) {
            $query->whereHas('user', function ($q) use ($departmentId) {
                $q->where('department_id', $departmentId);
            });
        }

        return $query->selectRaw('MONTH(from_date) as month, COUNT(*) as count')
            ->groupBy('month')
            ->orderByDesc('count')
            ->limit(5)
            ->get()
            ->map(function ($item) {
                return [
                    'period' => Carbon::create(null, $item->month)->format('F'),
                    'count' => $item->count,
                    'reason' => null,
                ];
            });
    }

    /**
     * Get top leave takers
     */
    protected function getTopLeaveTakers($year, $departmentId = null)
    {
        $query = $this->scopedLeaveQuery()->whereYear('from_date', $year)
            ->whereIn('status', ['approved', 'pending']);

        if ($departmentId) {
            $query->whereHas('user', function ($q) use ($departmentId) {
                $q->where('department_id', $departmentId);
            });
        }

        return $query->select(
            'user_id',
            DB::raw('SUM(no_of_days) as total_days'),
            DB::raw("SUM(CASE WHEN status = 'approved' THEN no_of_days ELSE 0 END) as approved_days"),
            DB::raw("SUM(CASE WHEN status = 'pending' THEN no_of_days ELSE 0 END) as pending_days")
        )
            ->groupBy('user_id')
            ->orderByDesc('total_days')
            ->limit(5)
            ->with(['user.department'])
            ->get()
            ->map(function ($item) {
                return [
                    'employee_name' => $item->user->name ?? '—',
                    'department' => $item->user->department->name ?? '—',
                    'total_days' => (int) $item->total_days,
                    'approved_days' => (int) $item->approved_days,
                    'pending_days' => (int) $item->pending_days,
                ];
            });
    }
}
