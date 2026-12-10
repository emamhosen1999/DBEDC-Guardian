<?php

namespace App\Http\Controllers;

use App\Http\Requests\BulkLeaveRequest;
use App\Http\Resources\LeaveResource;
use App\Models\HRM\Department;
use App\Models\HRM\Holiday;
use App\Models\HRM\Leave;
use App\Models\HRM\LeaveSetting;
use App\Models\User;
use App\Services\Access\DepartmentScope;
use App\Services\Leave\BulkLeaveService;
use App\Services\Leave\LeaveBalanceSummaryService;
use App\Services\Leave\LeaveCrudService;
use App\Services\Leave\LeaveQueryService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BulkLeaveController extends Controller
{
    public function __construct(
        private BulkLeaveService $bulkLeaveService,
        private LeaveQueryService $queryService
    ) {}

    /**
     * Validate bulk leave dates before submission
     */
    public function validateDates(BulkLeaveRequest $request): JsonResponse
    {
        try {
            $results = $this->bulkLeaveService->validateDates($request->validated());

            return response()->json([
                'success' => true,
                'validation_results' => $results['validation_results'],
                'estimated_balance_impact' => $results['estimated_balance_impact'],
            ]);
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'error' => 'An error occurred during validation.',
                'details' => config('app.debug') ? $e->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    /**
     * Create bulk leave records
     */
    public function store(BulkLeaveRequest $request): JsonResponse
    {
        try {
            $result = $this->bulkLeaveService->processBulkLeave($request->validated());

            // Follow exact same response structure as single leave form but optimized for bulk
            if ($result['success'] && count($result['created_leaves']) > 0) {
                // Create bulk success message similar to single leave
                $totalCreated = count($result['created_leaves']);
                $totalFailed = count($result['failed_dates'] ?? []);

                if ($totalFailed > 0) {
                    $message = "{$totalCreated} leave requests created successfully, {$totalFailed} failed";
                } else {
                    $message = "All {$totalCreated} leave requests created successfully";
                }

                // Get only updated leave statistics without full pagination data
                $userId = $request->input('user_id');
                $year = now()->year;

                // Get updated leave types and counts
                $leaveTypes = LeaveSetting::all();
                $leaveCounts = $this->leaveCountsForUser((string) $userId, (int) $year, $leaveTypes);

                $response = [
                    'success' => true,
                    'message' => $message,
                    // Return only the created leaves, not all paginated data
                    'created_leaves' => collect($result['created_leaves'])->map(function ($leave) use ($request) {
                        return array_merge(
                            (new LeaveResource($leave->load('employee')))->toArray($request),
                            [
                                'month' => is_string($leave->from_date)
                                    ? date('F', strtotime($leave->from_date))
                                    : $leave->from_date->format('F'),
                                'year' => is_string($leave->from_date)
                                    ? date('Y', strtotime($leave->from_date))
                                    : $leave->from_date->year,
                                'leave_type' => LeaveSetting::find($leave->leave_type)?->type,
                            ]
                        );
                    }),
                    // Updated leave data for balance updates
                    'leavesData' => [
                        'leaveTypes' => $leaveTypes,
                        'leaveCountsByUser' => [$userId => $leaveCounts],
                        'publicHolidays' => Holiday::active()
                            ->whereYear('from_date', $year)
                            ->get()
                            ->flatMap(function ($holiday) {
                                $dates = [];
                                $startDate = Carbon::parse($holiday->from_date);
                                $endDate = Carbon::parse($holiday->to_date);

                                while ($startDate->lte($endDate)) {
                                    $dates[] = [
                                        'date' => $startDate->format('Y-m-d'),
                                        'name' => $holiday->name,
                                    ];
                                    $startDate->addDay();
                                }

                                return $dates;
                            })->toArray(),
                    ],
                    'departments' => app(DepartmentScope::class)->applyToDepartments(Department::query(), Auth::user())->get(['id', 'name']),
                    // Bulk-specific summary data
                    'summary' => $result['summary'],
                    'failed_dates' => $result['failed_dates'] ?? [],
                ];

                return response()->json($response, 201);
            } else {
                // Handle case where no leaves were created
                return response()->json([
                    'success' => false,
                    'error' => $result['message'] ?? 'No leave requests could be created',
                    'message' => 'Failed to create bulk leave requests',
                    'summary' => $result['summary'] ?? null,
                    'failed_dates' => $result['failed_dates'] ?? [],
                ], 422);
            }
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'error' => 'An error occurred while processing bulk leave request.',
                'details' => config('app.debug') ? $e->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    /**
     * Get available leave types for the user with remaining balances
     */
    public function getLeaveTypes(Request $request): JsonResponse
    {
        try {
            $userId = $request->get('user_id', Auth::id());
            $year = $request->get('year', now()->year);

            // Get leave types
            $leaveTypes = LeaveSetting::all();

            // Calculate remaining balances for the specific user
            $leaveTypes = LeaveSetting::all();
            $leaveCounts = $this->leaveCountsForUser(
                (string) $userId,
                (int) $year,
                $leaveTypes
            )->keyBy('id');

            // Add remaining balance information to leave types
            $leaveTypesWithBalance = $leaveTypes->map(function ($type) use ($leaveCounts) {
                $balance = $leaveCounts->get($type->id);

                return [
                    'id' => $type->id,
                    'type' => $type->type,
                    'days' => $type->days,
                    'used' => $balance['days_used'] ?? 0,
                    'pending' => $balance['pending_days'] ?? 0,
                    'remaining' => $balance['remaining_days'] ?? (float) $type->days,
                ];
            });

            return response()->json([
                'success' => true,
                'leave_types' => $leaveTypesWithBalance,
                'user_id' => $userId,
                'year' => $year,
            ]);
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'error' => 'Failed to retrieve leave types.',
                'details' => config('app.debug') ? $e->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    /**
     * Get calendar data including existing leaves and holidays for the entire year
     */
    public function getCalendarData(Request $request): JsonResponse
    {
        try {
            $userId = $request->get('user_id', Auth::user()?->employee_id ?? Auth::id());
            $year = $request->get('year', now()->year);

            // Get existing leaves for the user for the entire year (removed month filtering)
            $existingLeaves = Leave::where('user_id', $userId)
                ->whereYear('from_date', $year)
                ->get(['from_date', 'to_date', 'status'])
                ->map(function ($leave) {
                    return [
                        'from_date' => Carbon::parse($leave->from_date)->format('Y-m-d'),
                        'to_date' => Carbon::parse($leave->to_date)->format('Y-m-d'),
                        'status' => $leave->status,
                    ];
                });

            // Get public holidays for the entire year
            $publicHolidays = Holiday::active()
                ->whereYear('from_date', $year)
                ->get()
                ->flatMap(function ($holiday) {
                    $dates = [];
                    $startDate = Carbon::parse($holiday->from_date);
                    $endDate = Carbon::parse($holiday->to_date);

                    while ($startDate->lte($endDate)) {
                        $dates[] = $startDate->format('Y-m-d');
                        $startDate->addDay();
                    }

                    return $dates;
                })->toArray();

            return response()->json([
                'success' => true,
                'data' => [
                    'existingLeaves' => $existingLeaves,
                    'publicHolidays' => $publicHolidays,
                    'year' => $year,
                    'loadedAt' => now()->toISOString(),
                ],
            ]);
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'error' => 'Failed to retrieve calendar data.',
                'details' => config('app.debug') ? $e->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    /**
     * Bulk delete leave records
     */
    public function bulkDelete(Request $request): JsonResponse
    {
        try {
            // Validate the request
            $request->validate([
                'leave_ids' => 'required|array|min:1',
                'leave_ids.*' => 'required|integer|exists:leaves,id',
            ]);

            $leaveIds = $request->input('leave_ids');
            $currentUserId = Auth::id();

            // Get the leaves to be deleted with their user info for authorization
            $leavesToDelete = Leave::whereIn('id', $leaveIds)
                ->with('employee:employee_id,name')
                ->get();

            if ($leavesToDelete->isEmpty()) {
                return response()->json([
                    'success' => false,
                    'error' => 'No valid leave records found for deletion',
                    'message' => 'Failed to delete leave requests',
                ], 404);
            }

            // Check permissions for deletion
            $user = Auth::user();
            $canDeleteAnyLeaves = $user->hasPermissionTo('leaves.delete');

            // If user doesn't have admin permissions, they can only delete their own leaves
            if (! $canDeleteAnyLeaves) {
                $unauthorizedLeaves = $leavesToDelete->filter(function ($leave) use ($currentUserId) {
                    return $leave->user_id !== $currentUserId;
                });

                if ($unauthorizedLeaves->isNotEmpty()) {
                    return response()->json([
                        'success' => false,
                        'error' => 'You are not authorized to delete some of the selected leave records',
                        'message' => 'Authorization failed',
                    ], 403);
                }
            }

            // Check if any leaves are already approved (cannot be deleted)
            $approvedLeaves = $leavesToDelete->filter(function ($leave) {
                return strtolower($leave->status) === 'approved';
            });

            if ($approvedLeaves->isNotEmpty()) {
                $approvedCount = $approvedLeaves->count();

                return response()->json([
                    'success' => false,
                    'error' => "Cannot delete {$approvedCount} approved leave request(s). Only pending or rejected leaves can be deleted.",
                    'message' => 'Cannot delete approved leaves',
                ], 422);
            }

            try {
                $deletedCount = DB::transaction(function () use ($leavesToDelete): int {
                    foreach ($leavesToDelete as $leave) {
                        app(LeaveCrudService::class)->deleteLeave((int) $leave->id);
                    }

                    return $leavesToDelete->count();
                });
            } catch (\RuntimeException $exception) {
                if ($exception->getCode() !== 422) {
                    throw $exception;
                }

                return response()->json([
                    'success' => false,
                    'error' => $exception->getMessage(),
                    'message' => 'Cannot delete leave requests',
                ], 422);
            }

            // Get updated leave statistics for affected users
            $affectedUserIds = $leavesToDelete->pluck('user_id')->unique();
            $updatedLeavesData = [];

            foreach ($affectedUserIds as $userId) {
                $year = now()->year;

                // Get updated leave types and counts for this user
                $leaveTypes = LeaveSetting::all();
                $leaveCounts = $this->leaveCountsForUser((string) $userId, (int) $year, $leaveTypes);

                $updatedLeavesData[$userId] = $leaveCounts;
            }

            // Prepare success message
            $message = $deletedCount === 1
                ? '1 leave request deleted successfully'
                : "{$deletedCount} leave requests deleted successfully";

            $response = [
                'success' => true,
                'message' => $message,
                'deleted_count' => $deletedCount,
                'deleted_leaves' => $leavesToDelete->map(function ($leave) {
                    return [
                        'id' => $leave->id,
                        'user_id' => $leave->user_id,
                        'employee_name' => $leave->employee->name ?? 'Unknown',
                        'from_date' => $leave->from_date,
                        'to_date' => $leave->to_date,
                        'leave_type' => $leave->leave_type,
                    ];
                }),
                // Updated leave data for balance updates
                'leavesData' => [
                    'leaveTypes' => LeaveSetting::all(),
                    'leaveCountsByUser' => $updatedLeavesData,
                    'publicHolidays' => Holiday::active()
                        ->whereYear('from_date', now()->year)
                        ->get()
                        ->flatMap(function ($holiday) {
                            $dates = [];
                            $startDate = Carbon::parse($holiday->from_date);
                            $endDate = Carbon::parse($holiday->to_date);

                            while ($startDate->lte($endDate)) {
                                $dates[] = [
                                    'date' => $startDate->format('Y-m-d'),
                                    'name' => $holiday->name,
                                ];
                                $startDate->addDay();
                            }

                            return $dates;
                        })->toArray(),
                ],
                'departments' => app(DepartmentScope::class)->applyToDepartments(Department::query(), Auth::user())->get(['id', 'name']),
            ];

            return response()->json($response, 200);

        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'error' => 'Validation failed',
                'details' => $e->errors(),
                'message' => 'Invalid request data',
            ], 422);
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'error' => 'An error occurred while deleting leave requests.',
                'details' => config('app.debug') ? $e->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    /**
     * @param  Collection<int, LeaveSetting>  $leaveTypes
     * @return Collection<int, array{id: int, leave_type: string, days_used: int|float, pending_days: int|float, remaining_days: int|float}>
     */
    private function leaveCountsForUser(string $userId, int $year, Collection $leaveTypes): Collection
    {
        $user = User::query()->find($userId);
        $summary = $user
            ? app(LeaveBalanceSummaryService::class)
                ->summarize(collect([$user]), $leaveTypes, $year)[(string) $user->getKey()] ?? null
            : null;

        return $leaveTypes->map(function (LeaveSetting $leaveType) use ($summary): array {
            $balance = $summary['by_type'][$leaveType->id] ?? [
                'allocated' => $leaveType->days,
                'used' => 0,
                'pending' => 0,
                'balance' => $leaveType->days,
            ];

            return [
                'id' => (int) $leaveType->id,
                'leave_type' => (string) $leaveType->type,
                'days_used' => $balance['used'],
                'pending_days' => $balance['pending'],
                'remaining_days' => $balance['balance'],
            ];
        })->values();
    }
}
