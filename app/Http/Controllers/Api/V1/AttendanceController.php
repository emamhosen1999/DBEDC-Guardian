<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ResolvesTeamMembers;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\AttendanceHistoryRequest;
use App\Http\Requests\Api\V1\AttendanceMonthlySummaryRequest;
use App\Http\Requests\Api\V1\PunchAttendanceRequest;
use App\Http\Responses\ApiResponse;
use App\Models\HRM\Attendance;
use App\Models\HRM\AttendanceLocationPoint;
use App\Models\HRM\AttendanceType;
use App\Models\User;
use App\Models\WorkLocation;
use App\Repositories\AttendanceRepository;
use App\Services\Access\DepartmentScope;
use App\Services\Access\SelfAdministration;
use App\Services\Attendance\AttendanceDayPartitionService;
use App\Services\Attendance\AttendancePunchService;
use App\Services\Attendance\AttendanceQueryService;
use App\Services\Attendance\AttendanceValidatorFactory;
use App\Services\Attendance\Contracts\ScheduleResolver;
use App\Services\Attendance\HolidayService;
use App\Services\Attendance\OvertimeTotals;
use App\Services\Attendance\UpcomingShiftService;
use App\Services\Realtime\RealtimeSignal;
use App\Support\Attendance\AttendanceSymbol;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

class AttendanceController extends Controller
{
    use ApiResponse;
    use ResolvesTeamMembers;

    /** Web route gate for marking attendance (routes/web.php attendance.correct|create|update). */
    private const MARK_PRESENT_PERMISSIONS = ['attendance.correct', 'attendance.create', 'attendance.update'];

    protected AttendanceRepository $attendanceRepository;

    protected AttendanceQueryService $attendanceQueryService;

    protected UpcomingShiftService $upcomingShiftService;

    public function __construct(
        AttendanceRepository $attendanceRepository,
        AttendanceQueryService $attendanceQueryService,
        UpcomingShiftService $upcomingShiftService
    ) {
        $this->attendanceRepository = $attendanceRepository;
        $this->attendanceQueryService = $attendanceQueryService;
        $this->upcomingShiftService = $upcomingShiftService;
    }

    public function today(Request $request): JsonResponse
    {
        $currentUser = $request->user();

        try {
            $todayData = $this->attendanceQueryService->getTodayAttendance($currentUser->employee_id ?? $currentUser->getKey());
            $trackingConfig = $this->locationTrackingConfig($currentUser);
            $todayData['location_tracking_enabled'] = $trackingConfig['enabled'];
            $todayData['location_tracking_interval_minutes'] = $trackingConfig['interval_minutes'];

            return $this->successResponse($todayData);
        } catch (\Throwable $exception) {
            report($exception);

            return $this->errorResponse('An error occurred while retrieving attendance data.', 'INTERNAL_SERVER_ERROR', 500);
        }
    }

    /**
     * Resolve location tracking from the employee's effective methods and the
     * interval configured on each matching work-location attendance type.
     *
     * @return array{enabled: bool, interval_minutes: int}
     */
    private function locationTrackingConfig(User $user): array
    {
        $trackingTypes = $user->resolvedAttendanceTypes()
            ->filter(fn (AttendanceType $type) => $type->requiresLocation());

        if ($trackingTypes->isEmpty()) {
            return ['enabled' => false, 'interval_minutes' => 30];
        }

        $locationTypes = $user->work_location_id
            ? WorkLocation::query()->with('attendanceTypes')->find($user->work_location_id)?->attendanceTypes ?? collect()
            : collect();

        $intervals = $trackingTypes->map(function (AttendanceType $type) use ($locationTypes): int {
            $locationType = $locationTypes->firstWhere('id', $type->getKey());
            $intervalMinutes = (int) ($locationType?->pivot?->tracking_interval_minutes ?? 30);

            return min(1440, max(1, $intervalMinutes));
        });

        return [
            'enabled' => true,
            'interval_minutes' => (int) $intervals->min(),
        ];
    }

    public function history(AttendanceHistoryRequest $request): JsonResponse
    {
        $currentUser = $request->user();
        $scope = (string) $request->input('scope', 'self');
        $isTeamScope = $scope === 'team';

        if ($isTeamScope && ! $this->isManagerUser($currentUser)) {
            return $this->errorResponse('You are not authorized to access team attendance history.', 'FORBIDDEN', 403);
        }

        try {
            $teamMemberIds = $isTeamScope ? $this->resolveTeamMemberIds($currentUser) : [];
            $filters = [
                'user_id' => $isTeamScope ? null : ($currentUser->employee_id ?? $currentUser->getKey()),
                'team_member_ids' => $isTeamScope ? $teamMemberIds : null,
                'currentMonth' => (int) $request->input('currentMonth', now()->month),
                'currentYear' => (int) $request->input('currentYear', now()->year),
                'scope' => $scope,
                'employee' => trim((string) $request->input('employee', '')),
                'page' => (int) $request->input('page', 1),
                'per_page' => (int) $request->input('perPage', 10),
            ];

            $historyData = $this->attendanceQueryService->getAttendanceHistory(
                $currentUser->employee_id ?? $currentUser->getKey(),
                $filters
            );

            return $this->successResponse($historyData);
        } catch (\Throwable $exception) {
            report($exception);

            return $this->errorResponse('Failed to fetch attendance history.', 'INTERNAL_SERVER_ERROR', 500);
        }
    }

    public function dailyTimesheet(Request $request): JsonResponse
    {
        $currentUser = $request->user();

        if (! $this->isManagerUser($currentUser)) {
            return response()->json([
                'success' => false,
                'message' => 'You are not authorized to access daily timesheet data.',
            ], 403);
        }

        $validated = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'page' => ['nullable', 'integer', 'min:1'],
            'perPage' => ['nullable', 'integer', 'min:1', 'max:100'],
            'employee' => ['nullable', 'string', 'max:120'],
        ]);

        $selectedDate = (string) ($validated['date'] ?? now()->toDateString());
        $page = (int) ($validated['page'] ?? 1);
        $perPage = (int) ($validated['perPage'] ?? 10);
        $employeeKeyword = trim((string) ($validated['employee'] ?? ''));

        try {
            $teamMemberIds = $this->resolveTeamMemberIds($currentUser);

            $usersWithAttendanceQuery = User::query()
                ->whereIn('employee_id', $teamMemberIds)
                ->whereHas('roles', function ($query) {
                    $query->where('name', 'Employee');
                })
                ->whereHas('attendances', function ($query) use ($selectedDate) {
                    $query->where(fn ($q) => $q->whereNotNull('punchin')->orWhere('symbol', AttendanceSymbol::PRESENT))
                        ->whereDate('date', $selectedDate);
                });

            if ($employeeKeyword !== '') {
                $usersWithAttendanceQuery->where(function ($query) use ($employeeKeyword) {
                    $query->where('name', 'like', '%'.$employeeKeyword.'%')
                        ->orWhere('employee_id', 'like', '%'.$employeeKeyword.'%');
                });
            }

            $usersWithAttendance = $usersWithAttendanceQuery->get();
            $paginatedUsers = $usersWithAttendance->forPage($page, $perPage)->values();
            $userIds = $paginatedUsers->pluck('employee_id')->all();

            $attendanceRecords = Attendance::query()
                ->with(['user.designation'])
                ->where(fn ($q) => $q->whereNotNull('punchin')->orWhere('symbol', AttendanceSymbol::PRESENT))
                ->whereDate('date', $selectedDate)
                ->whereIn('user_id', $userIds)
                ->orderBy('user_id')
                ->orderBy('punchin')
                ->get();

            $attendances = $attendanceRecords->groupBy('user_id')->map(function ($userAttendances) {
                $firstRecord = $userAttendances->first();
                $user = $firstRecord?->user;
                $sortedPunches = $userAttendances->sortBy('punchin')->values();

                $totalWorkMinutes = 0;
                $completePunches = 0;
                $hasIncompletePunch = false;

                $punches = $sortedPunches->map(function (Attendance $record) use (&$totalWorkMinutes, &$completePunches, &$hasIncompletePunch) {
                    if ($record->punchin && $record->punchout) {
                        $punchIn = Carbon::parse($record->punchin);
                        $punchOut = Carbon::parse($record->punchout);

                        if ($punchOut->lt($punchIn)) {
                            $punchOut->addDay();
                        }

                        $totalWorkMinutes += $punchIn->diffInMinutes($punchOut);
                        $completePunches++;
                    } elseif ($record->punchin && ! $record->punchout) {
                        $hasIncompletePunch = true;
                    }

                    return [
                        'id' => $record->id,
                        'date' => $record->date,
                        'punch_in' => $record->punchin,
                        'punch_out' => $record->punchout,
                        'punchin_location' => $record->punchin_location_array,
                        'punchout_location' => $record->punchout_location_array,
                    ];
                })->values();

                $firstPunch = $sortedPunches->first();
                $lastCompletePunch = $sortedPunches->whereNotNull('punchout')->last();

                return [
                    'id' => 'user-'.($user?->id ?? 'unknown'),
                    'user_id' => (string) ($user?->id ?? ''),
                    'user' => $this->transformUserForAttendanceCards($user),
                    'date' => $firstRecord?->date,
                    'punchin_time' => $firstPunch?->punchin,
                    'punchout_time' => $lastCompletePunch?->punchout,
                    'punchin_location' => $firstPunch?->punchin_location_array,
                    'punchout_location' => $lastCompletePunch?->punchout_location_array,
                    'total_work_minutes' => round($totalWorkMinutes, 2),
                    'punch_count' => $userAttendances->count(),
                    'complete_punches' => $completePunches,
                    'has_incomplete_punch' => $hasIncompletePunch,
                    'first_punch_date' => $firstRecord?->date,
                    'last_punch_date' => $sortedPunches->last()?->date,
                    'punches' => $punches,
                ];
            })->values();

            $totalUsers = $usersWithAttendance->count();
            $lastPage = max(1, (int) ceil($totalUsers / max($perPage, 1)));

            // Absent list: the SAME team (scope) as the present list — never every Employee in the company.
            $allEmployeeUsersQuery = User::query()
                ->whereIn('employee_id', $teamMemberIds)
                ->whereHas('roles', function ($query) {
                    $query->where('name', 'Employee');
                })
                ->with('designation');

            if ($employeeKeyword !== '') {
                $allEmployeeUsersQuery->where(function ($query) use ($employeeKeyword) {
                    $query->where('name', 'like', '%'.$employeeKeyword.'%')
                        ->orWhere('employee_id', 'like', '%'.$employeeKeyword.'%');
                });
            }

            $allEmployeeUsers = $allEmployeeUsersQuery->get();

            $presentUserIds = User::query()
                ->whereIn('employee_id', $teamMemberIds)
                ->whereHas('roles', function ($query) {
                    $query->where('name', 'Employee');
                })
                ->whereHas('attendances', function ($query) use ($selectedDate) {
                    $query->where(fn ($q) => $q->whereNotNull('punchin')->orWhere('symbol', AttendanceSymbol::PRESENT))
                        ->whereDate('date', $selectedDate);
                })
                ->pluck('employee_id');

            $absentUsers = $allEmployeeUsers->filter(function (User $user) use ($presentUserIds) {
                return ! $presentUserIds->contains($user->employee_id ?? $user->getKey());
            })->values();

            $absentUserIds = $absentUsers->pluck('employee_id')->all();
            $leaveUserColumn = $this->resolveLeavesUserColumn();
            $leaves = collect();

            if (
                $absentUserIds !== []
                && $leaveUserColumn
                && Schema::hasTable('leaves')
                && Schema::hasTable('leave_settings')
            ) {
                $leaves = DB::table('leaves')
                    ->join('leave_settings', 'leaves.leave_type', '=', 'leave_settings.id')
                    ->select(
                        'leaves.id',
                        "leaves.{$leaveUserColumn} as user_id",
                        'leaves.leave_type',
                        'leave_settings.type as leave_type_name',
                        'leaves.from_date',
                        'leaves.to_date',
                        'leaves.no_of_days',
                        'leaves.status'
                    )
                    ->whereDate('leaves.from_date', '<=', $selectedDate)
                    ->whereDate('leaves.to_date', '>=', $selectedDate)
                    ->whereIn("leaves.{$leaveUserColumn}", $absentUserIds)
                    ->orderBy('leaves.from_date')
                    ->orderBy('leaves.id')
                    ->get()
                    ->map(function ($leave) {
                        return [
                            'id' => (int) ($leave->id ?? 0),
                            'user_id' => (string) ($leave->user_id ?? ''),
                            'leave_type' => (int) ($leave->leave_type ?? 0),
                            'leave_type_name' => $leave->leave_type_name,
                            'from_date' => $leave->from_date,
                            'to_date' => $leave->to_date,
                            'no_of_days' => (int) ($leave->no_of_days ?? 0),
                            'status' => $leave->status,
                        ];
                    })
                    ->values();
            }

            $serializedAbsentUsers = $absentUsers->map(function (User $user) {
                return $this->transformUserForAttendanceCards($user);
            })->values();

            return response()->json([
                'success' => true,
                'data' => [
                    'selected_date' => $selectedDate,
                    'attendances' => $attendances,
                    'absent_users' => $serializedAbsentUsers,
                    'leaves' => $leaves,
                    'pagination' => [
                        'current_page' => $page,
                        'last_page' => $lastPage,
                        'per_page' => $perPage,
                        'total' => $totalUsers,
                    ],
                    'summary' => [
                        'present_count' => $attendances->count(),
                        'absent_count' => $serializedAbsentUsers->count(),
                        'total_count' => $attendances->count() + $serializedAbsentUsers->count(),
                    ],
                ],
            ]);
        } catch (\Throwable $exception) {
            report($exception);

            return response()->json([
                'success' => false,
                'message' => 'An error occurred while retrieving daily timesheet data.',
            ], 500);
        }
    }

    public function presentUsersForDate(Request $request): JsonResponse
    {
        $currentUser = $request->user();

        if (! $this->isManagerUser($currentUser)) {
            return response()->json([
                'success' => false,
                'message' => 'You are not authorized to access present users data.',
            ], 403);
        }

        $validated = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'page' => ['nullable', 'integer', 'min:1'],
            'perPage' => ['nullable', 'integer', 'min:1', 'max:100'],
            'employee' => ['nullable', 'string', 'max:120'],
        ]);

        $selectedDate = (string) $validated['date'];
        $page = (int) ($validated['page'] ?? 1);
        $perPage = (int) ($validated['perPage'] ?? 10);
        $employeeKeyword = trim((string) ($validated['employee'] ?? ''));

        try {
            $teamMemberIds = $this->resolveTeamMemberIds($currentUser);

            $usersWithAttendanceQuery = User::query()
                ->whereIn('employee_id', $teamMemberIds)
                ->whereHas('roles', function ($query) {
                    $query->where('name', 'Employee');
                })
                ->whereHas('attendances', function ($query) use ($selectedDate) {
                    $query->where(fn ($q) => $q->whereNotNull('punchin')->orWhere('symbol', AttendanceSymbol::PRESENT))
                        ->whereDate('date', $selectedDate);
                });

            if ($employeeKeyword !== '') {
                $usersWithAttendanceQuery->where(function ($query) use ($employeeKeyword) {
                    $query->where('name', 'like', '%'.$employeeKeyword.'%')
                        ->orWhere('employee_id', 'like', '%'.$employeeKeyword.'%');
                });
            }

            $usersWithAttendance = $usersWithAttendanceQuery->get();
            $paginatedUsers = $usersWithAttendance->forPage($page, $perPage);
            $userIds = $paginatedUsers->pluck('employee_id')->all();

            $attendanceRecords = Attendance::query()
                ->with('user')
                ->where(fn ($q) => $q->whereNotNull('punchin')->orWhere('symbol', AttendanceSymbol::PRESENT))
                ->whereDate('date', $selectedDate)
                ->whereIn('user_id', $userIds)
                ->orderBy('user_id')
                ->orderBy('punchin')
                ->get();

            if ($attendanceRecords->isEmpty()) {
                return response()->json([
                    'message' => 'No attendance records found for the selected date.',
                    'attendances' => [],
                    'current_page' => (int) $page,
                    'last_page' => 1,
                    'total' => 0,
                ]);
            }

            $groupedByUser = $attendanceRecords->groupBy('user_id')->map(function ($userAttendances) {
                $firstRecord = $userAttendances->first();
                $user = $firstRecord?->user;
                $sortedPunches = $userAttendances->sortBy('punchin');

                $totalWorkMinutes = 0;
                $completePunches = 0;
                $hasIncompletePunch = false;

                $punches = $sortedPunches->map(function (Attendance $record) use (&$totalWorkMinutes, &$completePunches, &$hasIncompletePunch) {
                    if ($record->punchin && $record->punchout) {
                        $punchIn = Carbon::parse($record->punchin);
                        $punchOut = Carbon::parse($record->punchout);

                        if ($punchOut->lt($punchIn)) {
                            $punchOut->addDay();
                        }

                        $totalWorkMinutes += $punchIn->diffInMinutes($punchOut);
                        $completePunches++;
                    } elseif ($record->punchin && ! $record->punchout) {
                        $hasIncompletePunch = true;
                    }

                    return [
                        'punch_in' => $record->punchin,
                        'punch_out' => $record->punchout,
                        'id' => $record->id,
                        'date' => $record->date,
                        'punchin_location' => $record->punchin_location_array,
                        'punchout_location' => $record->punchout_location_array,
                    ];
                })->values();

                $firstPunch = $sortedPunches->first();
                $lastCompletePunch = $sortedPunches->whereNotNull('punchout')->last();

                return [
                    'id' => 'user-'.($user?->id ?? 'unknown'),
                    'user_id' => (string) ($user?->id ?? ''),
                    'user' => [
                        'id' => (string) ($user?->id ?? ''),
                        'name' => $user?->name,
                        'employee_id' => $user?->employee_id,
                        'phone' => $user?->phone,
                        'profile_image' => $user?->profile_image,
                        'profile_image_url' => $user?->profile_image_url,
                    ],
                    'date' => $firstRecord?->date,
                    'punchin_time' => $firstPunch?->punchin,
                    'punchout_time' => $lastCompletePunch?->punchout,
                    'punchin_location' => $firstPunch?->punchin_location_array,
                    'punchout_location' => $lastCompletePunch?->punchout_location_array,
                    'total_work_minutes' => round($totalWorkMinutes, 2),
                    'punch_count' => $userAttendances->count(),
                    'complete_punches' => $completePunches,
                    'has_incomplete_punch' => $hasIncompletePunch,
                    'first_punch_date' => $firstRecord?->date,
                    'last_punch_date' => $sortedPunches->last()?->date,
                    'punches' => $punches,
                ];
            })->values();

            $totalUsers = $usersWithAttendance->count();
            $lastPage = (int) ceil($totalUsers / max($perPage, 1));

            return response()->json([
                'attendances' => $groupedByUser,
                'current_page' => (int) $page,
                'last_page' => max(1, $lastPage),
                'total' => (int) $totalUsers,
            ]);
        } catch (\Throwable $exception) {
            report($exception);

            return response()->json([
                'error' => 'An error occurred while retrieving present users data.',
                'details' => $exception->getMessage(),
            ], 500);
        }
    }

    public function absentUsersForDate(Request $request): JsonResponse
    {
        $currentUser = $request->user();

        if (! $this->isManagerUser($currentUser)) {
            return response()->json([
                'success' => false,
                'message' => 'You are not authorized to access absent users data.',
            ], 403);
        }

        $validated = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'employee' => ['nullable', 'string', 'max:120'],
        ]);

        $selectedDate = (string) $validated['date'];
        $employeeKeyword = trim((string) ($validated['employee'] ?? ''));

        try {
            $teamMemberIds = $this->resolveTeamMemberIds($currentUser);

            $allUsersQuery = User::query()
                ->whereIn('employee_id', $teamMemberIds)
                ->whereHas('roles', function ($query) {
                    $query->where('name', 'Employee');
                });

            if ($employeeKeyword !== '') {
                $allUsersQuery->where(function ($query) use ($employeeKeyword) {
                    $query->where('name', 'like', '%'.$employeeKeyword.'%')
                        ->orWhere('employee_id', 'like', '%'.$employeeKeyword.'%');
                });
            }

            $allUsers = $allUsersQuery->get();

            $presentUserIds = User::query()
                ->whereIn('employee_id', $teamMemberIds)
                ->whereHas('roles', function ($query) {
                    $query->where('name', 'Employee');
                })
                ->whereHas('attendances', function ($query) use ($selectedDate) {
                    $query->where(fn ($q) => $q->whereNotNull('punchin')->orWhere('symbol', AttendanceSymbol::PRESENT))
                        ->whereDate('date', $selectedDate);
                })
                ->pluck('employee_id');

            $absentUsers = $allUsers->filter(function (User $user) use ($presentUserIds) {
                return ! $presentUserIds->contains($user->employee_id ?? $user->getKey());
            })->values();

            // Kept before partition() reassigns $absentUsers below: the today-based
            // summary needs every non-present user, not just the 24h "absent" split.
            $nonPresentUsers = $absentUsers;

            $parsedDate = Carbon::parse($selectedDate);

            // Upcoming keeps the 24h window (today + tomorrow) for its own tab.
            $partition = $this->upcomingShiftService->partition($parsedDate, $allUsers, $absentUsers);
            $upcomingUsers = $partition['upcoming'];

            // Absent / Off — and the summary counts — are strictly today-based, so
            // a member who missed today's shift shows as Absent (and in the Absent
            // list) even if they are also rostered tomorrow. This keeps the Absent
            // tab and the Absent stat consistent.
            $todayPartition = $this->upcomingShiftService->todayPartition($parsedDate, $nonPresentUsers);
            $absentUsers = $todayPartition['absent'];
            $offUsers = $todayPartition['off'];

            $leaveUserColumn = $this->resolveLeavesUserColumn();
            $todayLeaves = collect();

            if (
                $leaveUserColumn
                && Schema::hasTable('leaves')
                && Schema::hasTable('leave_settings')
                && $absentUsers->isNotEmpty()
            ) {
                $todayLeaves = DB::table('leaves')
                    ->join('leave_settings', 'leaves.leave_type', '=', 'leave_settings.id')
                    ->select('leaves.*', 'leave_settings.type as leave_type')
                    ->whereDate('leaves.from_date', '<=', $selectedDate)
                    ->whereDate('leaves.to_date', '>=', $selectedDate)
                    ->whereIn("leaves.{$leaveUserColumn}", $absentUsers->pluck('employee_id')->all())
                    ->get()
                    ->map(function ($leave) use ($leaveUserColumn) {
                        return [
                            'id' => (int) ($leave->id ?? 0),
                            'user_id' => (int) ($leave->{$leaveUserColumn} ?? 0),
                            'leave_type' => $leave->leave_type,
                            'status' => $leave->status,
                            'from_date' => $leave->from_date,
                            'to_date' => $leave->to_date,
                            'leave_type_name' => $leave->leave_type,
                        ];
                    })
                    ->values();
            }

            $serializedAbsentUsers = $absentUsers->map(function (User $user) {
                return [
                    'id' => (string) ($user->employee_id ?? $user->getKey()),
                    'name' => $user->name,
                    'employee_id' => $user->employee_id,
                    'email' => $user->email,
                    'phone' => $user->phone,
                    'profile_image' => $user->profile_image,
                    'profile_image_url' => $user->profile_image_url,
                    'shift_code' => $user->shift_code ?? null,
                    'shift_name' => $user->shift_name ?? null,
                    'shift_color' => $user->shift_color ?? null,
                    'shift_start' => $user->shift_start ?? null,
                    'shift_end' => $user->shift_end ?? null,
                ];
            })->values();

            $serializedOffUsers = $offUsers->map(function (User $user) {
                return [
                    'id' => (string) ($user->employee_id ?? $user->getKey()),
                    'name' => $user->name,
                    'employee_id' => $user->employee_id,
                    'email' => $user->email,
                    'phone' => $user->phone,
                    'profile_image' => $user->profile_image,
                    'profile_image_url' => $user->profile_image_url,
                ];
            })->values();

            $serializedUpcomingUsers = $upcomingUsers->map(function (User $user) {
                return [
                    'id' => (string) ($user->employee_id ?? $user->getKey()),
                    'name' => $user->name,
                    'employee_id' => $user->employee_id,
                    'email' => $user->email,
                    'phone' => $user->phone,
                    'profile_image' => $user->profile_image,
                    'profile_image_url' => $user->profile_image_url,
                    'shift_start_time' => $user->shift_start_time,
                    'shift_code' => $user->shift_code ?? null,
                    'shift_name' => $user->shift_name ?? null,
                    'shift_color' => $user->shift_color ?? null,
                    'shift_start' => $user->shift_start ?? null,
                    'shift_end' => $user->shift_end ?? null,
                    'shift_date' => $user->shift_date ?? null,
                    'shift_day_label' => $user->shift_day_label ?? null,
                ];
            })->values();

            return response()->json([
                'absent_users' => $serializedAbsentUsers,
                'off_users' => $serializedOffUsers,
                'upcoming_users' => $serializedUpcomingUsers,
                'upcoming_visible' => $this->upcomingShiftService->isVisibleFor($parsedDate),
                'leaves' => $todayLeaves,
                'total_absent' => $serializedAbsentUsers->count(),
                'total_off' => $serializedOffUsers->count(),
                'total_upcoming' => $serializedUpcomingUsers->count(),
                // Today-only headcount for the summary band. Present is added by
                // the client (it comes from the present endpoint); these three
                // plus present are mutually exclusive and sum to the whole team.
                // Sourced from the single AttendanceDayPartitionService definition
                // so the mobile summary matches the web timesheet and team-day
                // exactly (on-leave members count as off_leave, never absent).
                'summary_counts' => $this->sharedSummaryCounts($selectedDate, $allUsers),
            ]);
        } catch (\Throwable $exception) {
            report($exception);

            return response()->json([
                'error' => 'An error occurred while retrieving absent users data.',
                'details' => $exception->getMessage(),
            ], 500);
        }
    }

    public function userLocationsForDate(Request $request): JsonResponse
    {
        $response = $this->teamLocations($request);
        $payload = $response->getData(true);

        if (($payload['success'] ?? false) !== true) {
            return $response;
        }

        return response()->json([
            'success' => true,
            'date' => $payload['data']['date'] ?? null,
            'locations' => $payload['data']['locations'] ?? [],
            'attendance_type_configs' => $payload['data']['attendance_type_configs'] ?? [],
        ]);
    }

    public function checkUserLocationUpdates(Request $request, string $date): JsonResponse
    {
        $currentUser = $request->user();

        if (! $this->isManagerUser($currentUser)) {
            return response()->json([
                'success' => false,
                'message' => 'You are not authorized to check location updates.',
            ], 403);
        }

        $validated = Validator::make(
            ['date' => $date],
            ['date' => 'required|date_format:Y-m-d']
        );

        if ($validated->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid date format. Please use YYYY-MM-DD.',
            ], 400);
        }

        try {
            $teamMemberIds = $this->resolveTeamMemberIds($currentUser);

            $lastUpdate = Attendance::query()
                ->whereIn('user_id', $teamMemberIds)
                ->whereDate('date', $date)
                ->max('updated_at');

            $lastUpdateTime = $lastUpdate ? Carbon::parse($lastUpdate) : null;

            return response()->json([
                'success' => true,
                'has_updates' => $lastUpdate !== null,
                'last_updated' => $lastUpdateTime?->toIso8601String(),
            ]);
        } catch (\Throwable $exception) {
            report($exception);

            return response()->json([
                'success' => false,
                'message' => 'Failed to check for location updates.',
                'error' => $exception->getMessage(),
            ], 500);
        }
    }

    public function checkTimesheetUpdates(Request $request, string $date, ?string $month = null): JsonResponse
    {
        $currentUser = $request->user();

        if (! $this->isManagerUser($currentUser)) {
            return response()->json([
                'success' => false,
                'message' => 'You are not authorized to check timesheet updates.',
            ], 403);
        }

        $validated = Validator::make(
            [
                'date' => $date,
                'month' => $month,
            ],
            [
                'date' => 'required|date_format:Y-m-d',
                'month' => 'nullable|date_format:Y-m',
            ]
        );

        if ($validated->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid date format. Please use YYYY-MM-DD for date and YYYY-MM for month.',
            ], 400);
        }

        try {
            $teamMemberIds = $this->resolveTeamMemberIds($currentUser);

            $query = Attendance::query()
                ->whereIn('user_id', $teamMemberIds)
                ->where(function ($q) use ($date, $month) {
                    $q->whereDate('date', $date);

                    if ($month) {
                        $year = (int) substr($month, 0, 4);
                        $monthNumber = (int) substr($month, 5, 2);

                        $q->orWhere(function ($orQuery) use ($year, $monthNumber) {
                            $orQuery->whereYear('date', $year)
                                ->whereMonth('date', $monthNumber);
                        });
                    }
                });

            $lastUpdate = $query->max('updated_at');
            $hasRecords = Attendance::query()->whereIn('user_id', $teamMemberIds)->whereDate('date', $date)->exists();

            return response()->json([
                'success' => true,
                'has_updates' => $lastUpdate !== null,
                'has_records' => $hasRecords,
                'last_updated' => $lastUpdate ? Carbon::parse($lastUpdate)->toIso8601String() : null,
            ]);
        } catch (\Throwable $exception) {
            report($exception);

            return response()->json([
                'success' => false,
                'message' => 'Failed to check for timesheet updates.',
                'error' => $exception->getMessage(),
            ], 500);
        }
    }

    public function teamLocations(Request $request): JsonResponse
    {
        $currentUser = $request->user();

        if (! $this->isManagerUser($currentUser)) {
            return response()->json([
                'success' => false,
                'message' => 'You are not authorized to access team location data.',
            ], 403);
        }

        $validated = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $selectedDate = (string) ($validated['date'] ?? now()->toDateString());

        try {
            $teamMemberIds = $this->resolveTeamMemberIds($currentUser);

            $attendances = Attendance::query()
                ->whereIn('user_id', $teamMemberIds)
                ->with(['user.designation', 'user.attendanceType', 'user.workLocation.attendanceType', 'media', 'locationPoints'])
                ->where(fn ($q) => $q->whereNotNull('punchin')->orWhere('symbol', AttendanceSymbol::PRESENT))
                ->whereDate('date', $selectedDate)
                ->orderBy('user_id')
                ->orderBy('punchin')
                ->get();

            $attendanceTypeConfigs = $this->buildAttendanceTypeConfigs();

            $locations = $attendances->groupBy('user_id')->map(function ($userPunches) {
                $user = $userPunches->first()?->user;
                $attendanceType = $user?->resolvedAttendanceType();
                $baseSlug = $attendanceType ? preg_replace('/_\d+$/', '', (string) $attendanceType->slug) : null;
                $requiresPhoto = in_array($baseSlug, ['geo_polygon', 'route_waypoint'], true);

                $cycles = $userPunches->map(function (Attendance $attendance) {
                    return [
                        'attendance_id' => $attendance->id,
                        'punchin_location' => $attendance->punchin_location_array,
                        'punchout_location' => $attendance->punchout_location_array,
                        'location_trace' => $attendance->locationPoints->map(fn ($point) => [
                            'lat' => (float) $point->latitude,
                            'lng' => (float) $point->longitude,
                            'captured_at' => $point->captured_at?->toIso8601String(),
                        ])->values()->all(),
                        'punchin_time' => $attendance->punchin,
                        'punchout_time' => $attendance->punchout,
                        'punchin_photo_url' => $attendance->punchin_photo_url,
                        'punchout_photo_url' => $attendance->punchout_photo_url,
                        'is_complete' => ! is_null($attendance->punchout),
                    ];
                })->values();

                $lastCycle = $cycles->last();

                return [
                    'user_id' => (string) ($user?->employee_id ?? $user?->getKey() ?? ''),
                    'name' => $user?->name ?? 'Unknown',
                    'profile_image_url' => $user?->profile_image_url,
                    'designation' => $user?->designation?->title ?? 'N/A',
                    'attendance_type' => $attendanceType ? [
                        'id' => (int) ($attendanceType->id ?? 0),
                        'name' => $attendanceType->name,
                        'slug' => $attendanceType->slug,
                        'base_slug' => $baseSlug,
                    ] : null,
                    'requires_photo' => $requiresPhoto,
                    'status' => ! empty($lastCycle['punchout_time']) ? 'completed' : 'active',
                    'cycles' => $cycles,
                    'punchin_location' => $lastCycle['punchin_location'] ?? null,
                    'punchout_location' => $lastCycle['punchout_location'] ?? null,
                    'punchin_time' => $lastCycle['punchin_time'] ?? null,
                    'punchout_time' => $lastCycle['punchout_time'] ?? null,
                ];
            })->values();

            return response()->json([
                'success' => true,
                'data' => [
                    'date' => $selectedDate,
                    'locations' => $locations,
                    'attendance_type_configs' => $attendanceTypeConfigs,
                    'stats' => $this->resolveTeamLocationStats($locations),
                ],
            ]);
        } catch (\Throwable $exception) {
            report($exception);

            return response()->json([
                'success' => false,
                'message' => 'An error occurred while retrieving team location data.',
            ], 500);
        }
    }

    public function monthlySummary(AttendanceMonthlySummaryRequest $request): JsonResponse
    {
        $currentUser = $request->user();
        $month = (int) $request->input('month', now()->month);
        $year = (int) $request->input('year', now()->year);

        try {
            $rangeStart = Carbon::createFromDate($year, $month, 1)->startOfDay();
            $rangeEnd = $rangeStart->copy()->endOfMonth()->endOfDay();
            $analysisEnd = $rangeEnd->isFuture() ? now()->endOfDay() : $rangeEnd;

            $officeStartTime = '09:00:00';
            $lateGraceMinutes = 15;
            $weekendDays = ['saturday', 'sunday'];

            if (Schema::hasTable('attendance_settings')) {
                $settings = DB::table('attendance_settings')
                    ->select('office_start_time', 'late_mark_after', 'weekend_days')
                    ->first();

                if ($settings) {
                    $officeStartTime = $settings->office_start_time ?: $officeStartTime;
                    $lateGraceMinutes = is_numeric($settings->late_mark_after)
                        ? (int) $settings->late_mark_after
                        : $lateGraceMinutes;
                    $weekendDays = $settings->weekend_days ?? $weekendDays;
                }
            }

            $normalizedWeekendDays = $this->normalizeWeekendDays($weekendDays);

            $holidayDates = [];

            // The ONE holiday definition (active only, annual_fixed recurrence expanded) - the same
            // service the web monthly grid uses, so the two show identical working-day counts.
            foreach (app(HolidayService::class)->forRange($rangeStart, $analysisEnd) as $holiday) {
                $holidayStart = Carbon::parse($holiday->from_date)->startOfDay()->max($rangeStart->copy()->startOfDay());
                $holidayEnd = Carbon::parse($holiday->to_date)->startOfDay()->min($analysisEnd->copy()->startOfDay());
                for ($dateCursor = $holidayStart->copy(); $dateCursor->lte($holidayEnd); $dateCursor->addDay()) {
                    $holidayDates[$dateCursor->format('Y-m-d')] = true;
                }
            }

            $scheduleResolver = app(ScheduleResolver::class);
            $workingDays = 0;
            $workingCursor = $rangeStart->copy()->startOfDay();

            while ($workingCursor->lte($analysisEnd)) {
                $dateKey = $workingCursor->format('Y-m-d');
                $schedule = $scheduleResolver->resolve($currentUser->id, $workingCursor);

                if ($schedule->isWorkingDay && ! isset($holidayDates[$dateKey])) {
                    $workingDays++;
                }

                $workingCursor->addDay();
            }

            $attendanceRecords = Attendance::query()
                ->where('user_id', $currentUser->id)
                ->where(fn ($q) => $q->whereNotNull('punchin')->orWhere('symbol', AttendanceSymbol::PRESENT))
                ->whereDate('date', '>=', $rangeStart->toDateString())
                ->whereDate('date', '<=', $analysisEnd->toDateString())
                ->orderBy('date')
                ->orderBy('punchin')
                ->get();

            $recordsByDate = $attendanceRecords->groupBy(function (Attendance $record) {
                return Carbon::parse($record->date)->format('Y-m-d');
            });

            $presentDays = 0;
            $lateArrivals = 0;
            $totalWorkMinutes = 0;
            $totalOvertimeMinutes = 0;

            foreach ($recordsByDate as $date => $records) {
                $presentDays++;

                $sortedRecords = $records->sortBy('punchin')->values();
                $firstPunchIn = $sortedRecords->first()?->punchin;

                if ($firstPunchIn) {
                    $lateThreshold = Carbon::parse($date.' '.$officeStartTime)->addMinutes($lateGraceMinutes);
                    $firstPunchInAt = Carbon::parse(
                        $date.' '.Carbon::parse($firstPunchIn)->format('H:i:s')
                    );

                    if ($firstPunchInAt->gt($lateThreshold)) {
                        $lateArrivals++;
                    }
                }

                $dailyMinutes = 0;

                foreach ($sortedRecords as $record) {
                    if (! $record->punchin || ! $record->punchout) {
                        continue;
                    }

                    $recordDate = Carbon::parse($record->date)->format('Y-m-d');
                    $punchInAt = Carbon::parse($recordDate.' '.Carbon::parse($record->punchin)->format('H:i:s'));
                    $punchOutAt = Carbon::parse($recordDate.' '.Carbon::parse($record->punchout)->format('H:i:s'));

                    if ($punchOutAt->lt($punchInAt)) {
                        $punchOutAt->addDay();
                    }

                    $dailyMinutes += $punchInAt->diffInMinutes($punchOutAt);
                }

                $totalWorkMinutes += $dailyMinutes;

                if ($dailyMinutes > 480) {
                    $totalOvertimeMinutes += ($dailyMinutes - 480);
                }
            }

            $leaveDays = 0;
            $leavesUserColumn = $this->resolveLeavesUserColumn();

            if (Schema::hasTable('leaves') && $leavesUserColumn) {
                $approvedLeaves = DB::table('leaves')
                    ->select('from_date', 'to_date')
                    ->where($leavesUserColumn, $currentUser->employee_id ?? $currentUser->getKey())
                    ->whereRaw('LOWER(status) = ?', ['approved'])
                    ->whereDate('from_date', '<=', $analysisEnd->toDateString())
                    ->whereDate('to_date', '>=', $rangeStart->toDateString())
                    ->get();

                $approvedLeaveDates = [];

                foreach ($approvedLeaves as $leave) {
                    $leaveStart = Carbon::parse($leave->from_date)->startOfDay();
                    $leaveEnd = Carbon::parse($leave->to_date)->startOfDay();

                    if ($leaveEnd->lt($rangeStart) || $leaveStart->gt($analysisEnd)) {
                        continue;
                    }

                    $effectiveStart = $leaveStart->copy()->max($rangeStart)->startOfDay();
                    $effectiveEnd = $leaveEnd->copy()->min($analysisEnd)->startOfDay();
                    $leaveCursor = $effectiveStart->copy();

                    while ($leaveCursor->lte($effectiveEnd)) {
                        $leaveDateKey = $leaveCursor->format('Y-m-d');
                        $schedule = $scheduleResolver->resolve($currentUser->id, $leaveCursor);

                        if ($schedule->isWorkingDay && ! isset($holidayDates[$leaveDateKey])) {
                            $approvedLeaveDates[$leaveDateKey] = true;
                        }

                        $leaveCursor->addDay();
                    }
                }

                $leaveDays = count($approvedLeaveDates);
            }

            $absentDays = max(0, $workingDays - $presentDays - $leaveDays);
            $totalHours = round($totalWorkMinutes / 60, 1);
            $averageDailyHours = $presentDays > 0
                ? round($totalHours / $presentDays, 1)
                : 0.0;
            $overtimeHours = round($totalOvertimeMinutes / 60, 1);
            // Approved overtime of the month (hourly claims in hours, day claims in days): what the Overtime tile shows.
            $approvedOt = app(OvertimeTotals::class)->forEmployee((string) $currentUser->employee_id, $rangeStart, $rangeEnd);

            return response()->json([
                'success' => true,
                'data' => [
                    'month' => $rangeStart->format('Y-m'),
                    'summary' => [
                        'working_days' => (int) $workingDays,
                        'present_days' => (int) $presentDays,
                        'absent_days' => (int) $absentDays,
                        'leave_days' => (int) $leaveDays,
                        'late_arrivals' => (int) $lateArrivals,
                        'total_hours' => $totalHours,
                        'average_daily_hours' => $averageDailyHours,
                        // Time punched beyond 8 h a day (unchanged, older app builds show it); the approved figures follow.
                        'overtime_hours' => $overtimeHours,
                        'approved_overtime_minutes' => $approvedOt['minutes'],
                        'approved_overtime_hours' => round($approvedOt['minutes'] / 60, 1),
                        'approved_overtime_days' => round($approvedOt['days'], 1),
                        'approved_overtime_days_paid' => round($approvedOt['days_paid'], 1),
                        'approved_overtime_days_replacement' => round($approvedOt['days_replacement'], 1),
                    ],
                ],
            ]);
        } catch (\Throwable $exception) {
            report($exception);

            return response()->json([
                'success' => false,
                'message' => 'An error occurred while retrieving attendance monthly summary.',
            ], 500);
        }
    }

    public function punch(PunchAttendanceRequest $request): JsonResponse
    {
        $user = $request->user();

        // Same permission as the web punch route (attendance.own.punch).
        if (! $user->can('attendance.own.punch')) {
            return response()->json([
                'status' => 'error',
                'message' => 'You do not have permission to punch attendance.',
            ], 403);
        }

        // Resolve the effective SET of allowed methods (override → location); OR-validate.
        $attendanceTypes = $user->resolvedAttendanceTypes();

        if ($attendanceTypes->isEmpty()) {
            return response()->json([
                'status' => 'error',
                'message' => User::CHECKIN_NOT_SET_UP_MESSAGE,
            ], 422);
        }

        $validation = $this->validateAnyAttendanceType($attendanceTypes, $request);
        if ($validation['status'] === 'error') {
            return response()->json($validation, $validation['code']);
        }

        $punchService = new AttendancePunchService;
        $result = $punchService->processPunch($user, $request);

        if ($result['status'] === 'error') {
            return response()->json($result, $result['code']);
        }

        // Realtime: notify the live attendance dashboard that today's presence changed.
        app(RealtimeSignal::class)->touch('attendance', now()->format('Y-m-d'), $user->employee_id ?? $user->getKey(), 'punch');

        return response()->json(array_merge(['success' => true], $result));
    }

    public function storeLocationPoints(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user->can('attendance.own.punch')) {
            return response()->json([
                'success' => false,
                'message' => 'You do not have permission to submit attendance location updates.',
            ], 403);
        }

        $validated = $request->validate([
            'attendance_id' => ['required', 'integer'],
            'points' => ['required', 'array', 'min:1', 'max:100'],
            'points.*.lat' => ['required', 'numeric', 'between:-90,90'],
            'points.*.lng' => ['required', 'numeric', 'between:-180,180'],
            'points.*.timestamp' => ['required', 'date'],
            'points.*.accuracy' => ['nullable', 'numeric', 'min:0', 'max:100000'],
        ]);

        $attendance = Attendance::query()
            ->whereKey($validated['attendance_id'])
            ->where('user_id', $user->getKey())
            ->first();

        if (! $attendance || ! $attendance->punchin) {
            return response()->json([
                'success' => false,
                'message' => 'The active attendance period could not be found.',
            ], 404);
        }

        $punchOut = $attendance->punchout;
        $now = now();
        $latestAllowedTime = $punchOut ?? $now->copy()->addMinutes(2);

        $rows = collect($validated['points'])
            ->map(function (array $point) use ($attendance, $latestAllowedTime, $now): ?array {
                $capturedAt = Carbon::parse($point['timestamp'])->setTimezone(config('app.timezone'));

                if ($capturedAt->lt($attendance->punchin) || $capturedAt->gt($latestAllowedTime) || $capturedAt->gt($now->copy()->addMinutes(2))) {
                    return null;
                }

                return [
                    'attendance_id' => $attendance->getKey(),
                    'captured_at' => $capturedAt->format('Y-m-d H:i:s.v'),
                    'latitude' => $point['lat'],
                    'longitude' => $point['lng'],
                    'accuracy' => $point['accuracy'] ?? null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            })
            ->filter()
            ->unique(fn (array $point) => $point['captured_at'])
            ->values()
            ->all();

        if ($rows !== []) {
            AttendanceLocationPoint::query()->upsert(
                $rows,
                ['attendance_id', 'captured_at'],
                ['latitude', 'longitude', 'accuracy', 'updated_at'],
            );
        }

        return response()->json([
            'success' => true,
            'accepted_count' => count($rows),
            'tracking_active' => $attendance->punchout === null,
        ]);
    }

    /**
     * Mobile team-attendance day partition. Renders the frozen partition shape
     * from the single AttendanceDayPartitionService definition so the mobile
     * screen and the web daily timesheet always show identical, correct numbers.
     */
    public function teamDay(Request $request): JsonResponse
    {
        $currentUser = $request->user();

        if (! $this->isManagerUser($currentUser)) {
            return $this->errorResponse('You are not authorized to access team attendance data.', 'FORBIDDEN', 403);
        }

        $validated = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'department_id' => ['nullable', 'integer'],
            'designation_id' => ['nullable', 'integer'],
        ]);

        $selectedDate = (string) ($validated['date'] ?? now()->toDateString());
        $departmentId = isset($validated['department_id']) ? (int) $validated['department_id'] : null;
        $designationId = isset($validated['designation_id']) ? (int) $validated['designation_id'] : null;

        try {
            $teamMemberIds = $this->resolveTeamMemberIds($currentUser);

            $data = app(AttendanceDayPartitionService::class)
                ->partition($selectedDate, $departmentId, $teamMemberIds, $designationId);

            return $this->successResponse($data);
        } catch (\Throwable $exception) {
            report($exception);

            return $this->errorResponse('An error occurred while retrieving team attendance data.', 'INTERNAL_SERVER_ERROR', 500);
        }
    }

    /**
     * Mobile parity for the web "mark as present" action: shift-based, idempotent
     * and audited via the shared AttendanceDayPartitionService::markPresent().
     */
    public function markPresent(Request $request): JsonResponse
    {
        $currentUser = $request->user();

        // Same permission as the web route (attendance.correct|create|update): being somebody's
        // manager is not, on its own, the right to write attendance.
        if (! $this->isManagerUser($currentUser) || ! $currentUser->canAny(self::MARK_PRESENT_PERMISSIONS)) {
            return $this->errorResponse('You are not authorized to mark attendance.', 'FORBIDDEN', 403);
        }

        $validated = $request->validate([
            'user_id' => ['required', 'string', 'exists:users,employee_id'],
            'date' => ['required', 'date_format:Y-m-d'],
        ]);

        // Being "a manager of someone" is not authority over every employee: the target must be one
        // this actor may manage (department scope + delegation subset rule). Self only through the
        // governed exception (access.self-administration), which is logged and announced.
        $scope = app(DepartmentScope::class);
        if (! $scope->isGlobal($currentUser) && ! $scope->canManage($currentUser, (string) $validated['user_id'])) {
            return $this->errorResponse('You do not have access to this employee.', 'FORBIDDEN', 403);
        }

        try {
            $attendance = app(AttendanceDayPartitionService::class)
                ->markPresent((string) $validated['user_id'], (string) $validated['date'], $request);

            if ((string) $validated['user_id'] === (string) $currentUser->getKey() && ! $scope->isGlobal($currentUser)) {
                app(SelfAdministration::class)->record(
                    $currentUser,
                    'attendance.mark-present',
                    'marked himself present ('.$validated['date'].') from the mobile app',
                    'attendance',
                    (string) $currentUser->getKey(),
                );
            }

            return $this->successResponse([
                'attendance' => [
                    'id' => (int) $attendance->id,
                    'user_id' => (string) $attendance->user_id,
                    'date' => $attendance->date instanceof CarbonInterface
                        ? $attendance->date->toDateString()
                        : (string) $attendance->date,
                    'punch_in' => $attendance->punchin ? Carbon::parse($attendance->punchin)->format('H:i') : null,
                    'punch_out' => $attendance->punchout ? Carbon::parse($attendance->punchout)->format('H:i') : null,
                ],
            ], 'Employee marked as present successfully');
        } catch (\Throwable $exception) {
            report($exception);

            return $this->errorResponse('Failed to mark employee as present.', 'INTERNAL_SERVER_ERROR', 500);
        }
    }

    /**
     * Today-based summary counts for the mobile team-attendance band, taken from
     * the shared partition definition so absent/off/upcoming match the web
     * timesheet and team-day. Keys are kept back-compatible ('off' carries the
     * combined off + leave headcount).
     *
     * @param  Collection<int, User>  $scopedUsers
     * @return array{absent: int, off: int, upcoming: int}
     */
    private function sharedSummaryCounts(string $date, $scopedUsers): array
    {
        $memberIds = $scopedUsers->pluck('employee_id')->all();

        $counts = app(AttendanceDayPartitionService::class)
            ->partition($date, null, $memberIds)['counts'];

        return [
            'absent' => (int) $counts['absent'],
            'off' => (int) $counts['off_leave'],
            'upcoming' => (int) $counts['upcoming'],
        ];
    }

    private function transformUserForAttendanceCards(?User $user): array
    {
        if (! $user) {
            return [
                'id' => 0,
                'name' => 'Unknown',
                'employee_id' => null,
                'email' => null,
                'phone' => null,
                'profile_image_url' => null,
                'designation' => [
                    'id' => null,
                    'title' => null,
                ],
            ];
        }

        return [
            'id' => (string) ($user->employee_id ?? $user->getKey()),
            'name' => $user->name,
            'employee_id' => $user->employee_id,
            'email' => $user->email,
            'phone' => $user->phone,
            'profile_image_url' => $user->profile_image_url,
            'designation' => [
                'id' => $user->designation_id ? (int) $user->designation_id : null,
                'title' => $user->designation?->title,
            ],
        ];
    }

    private function buildAttendanceTypeConfigs(): array
    {
        return AttendanceType::query()
            ->where('is_active', true)
            ->whereNotNull('config')
            ->get()
            ->map(function (AttendanceType $attendanceType) {
                $baseSlug = preg_replace('/_\d+$/', '', (string) $attendanceType->slug);

                if (! in_array($baseSlug, ['geo_polygon', 'route_waypoint'], true)) {
                    return null;
                }

                $config = is_array($attendanceType->config) ? $attendanceType->config : [];
                $hasPolygonData = ! empty($config['polygon']) || ! empty($config['polygons']);
                $hasRouteData = ! empty($config['waypoints']) || ! empty($config['routes']);

                if (! $hasPolygonData && ! $hasRouteData) {
                    return null;
                }

                return [
                    'id' => (int) $attendanceType->id,
                    'name' => $attendanceType->name,
                    'slug' => $attendanceType->slug,
                    'base_slug' => $baseSlug,
                    'config' => $config,
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    private function resolveTeamLocationStats($locations): array
    {
        $total = $locations->count();
        $active = $locations->filter(function ($location): bool {
            return ($location['status'] ?? 'active') === 'active';
        })->count();

        return [
            'total' => $total,
            'checked_in' => $active,
            'completed' => max(0, $total - $active),
        ];
    }

    private function normalizeWeekendDays(mixed $weekendDays): array
    {
        if (is_string($weekendDays)) {
            $decodedWeekendDays = json_decode($weekendDays, true);
            $weekendDays = is_array($decodedWeekendDays)
                ? $decodedWeekendDays
                : [$weekendDays];
        }

        if (! is_array($weekendDays) || $weekendDays === []) {
            return ['saturday', 'sunday'];
        }

        $normalizedWeekendDays = array_map(function ($day) {
            return strtolower(trim((string) $day));
        }, $weekendDays);

        $filteredWeekendDays = array_filter($normalizedWeekendDays, function ($day) {
            return $day !== '';
        });

        return array_values(array_unique($filteredWeekendDays));
    }

    private function isWeekendByConfig(Carbon $date, array $weekendDays): bool
    {
        return in_array(strtolower($date->format('l')), $weekendDays, true);
    }

    private function resolveLeavesUserColumn(): ?string
    {
        if (Schema::hasColumn('leaves', 'user_id')) {
            return 'user_id';
        }

        if (Schema::hasColumn('leaves', 'user')) {
            return 'user';
        }

        return null;
    }

    /**
     * Multi-method (OR) validation: valid if ANY allowed attendance type validates.
     */
    private function validateAnyAttendanceType($attendanceTypes, Request $request): array
    {
        $errors = [];
        foreach ($attendanceTypes as $attendanceType) {
            if (! $attendanceType || ! $attendanceType->is_active) {
                continue;
            }
            $result = $this->validateAttendanceType($attendanceType, $request);
            if (($result['status'] ?? null) === 'success') {
                return $result;
            }
            $errors[] = $result;
        }

        if (empty($errors)) {
            return ['status' => 'error', 'message' => User::CHECKIN_NOT_SET_UP_MESSAGE, 'code' => 422];
        }

        usort($errors, fn ($a, $b) => ($b['code'] ?? 0) <=> ($a['code'] ?? 0));

        return $errors[0];
    }

    private function validateAttendanceType($attendanceType, Request $request): array
    {
        try {
            $validator = AttendanceValidatorFactory::create($attendanceType, $request);

            return $validator->validate();
        } catch (\InvalidArgumentException $exception) {
            return [
                'status' => 'error',
                'message' => 'Invalid attendance type configuration: '.$exception->getMessage(),
                'code' => 422,
            ];
        } catch (\Throwable $exception) {
            Log::error('Attendance validation error: '.$exception->getMessage());

            return [
                'status' => 'error',
                'message' => 'Validation failed. Please try again.',
                'code' => 500,
            ];
        }
    }
}
