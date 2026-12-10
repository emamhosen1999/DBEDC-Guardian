<?php

namespace App\Http\Controllers;

use App\Exports\Register\ReportStyle;
use App\Jobs\ExportAttendanceReport;
use App\Models\HRM\AbsenceCase;
use App\Models\HRM\Attendance;
use App\Models\HRM\AttendanceAuditLog;
use App\Models\HRM\AttendanceSetting;
use App\Models\HRM\AttendanceType;
use App\Models\HRM\BiometricDevice;
use App\Models\HRM\Department;
use App\Models\HRM\Designation;
use App\Models\HRM\LeaveSetting;
use App\Models\User;
use App\Services\Access\DepartmentScope;
use App\Services\Access\SelfAdministration;
use App\Services\Attendance\AttendanceAuditService;
use App\Services\Attendance\AttendanceDayPartitionService;
use App\Services\Attendance\AttendancePunchService;
use App\Services\Attendance\AttendanceQueryService;
use App\Services\Attendance\AttendanceRegisterService;
use App\Services\Attendance\AttendanceReportService;
use App\Services\Attendance\AttendanceStatusService;
use App\Services\Attendance\AttendanceValidatorFactory;
use App\Services\Attendance\Contracts\ScheduleResolver;
use App\Services\Attendance\HolidayService;
use App\Services\Attendance\OvertimeTotals;
use App\Services\Attendance\RosterService;
use App\Services\Attendance\UpcomingShiftService;
use App\Services\Map\MapLayerRegistry;
use App\Support\Attendance\AttendanceSymbol;
use App\Traits\HandlesApiExceptions;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class AttendanceController extends Controller
{
    use HandlesApiExceptions;

    protected AttendanceReportService $attendanceReportService;

    protected AttendancePunchService $attendancePunchService;

    protected AttendanceQueryService $attendanceQueryService;

    protected UpcomingShiftService $upcomingShiftService;

    public function __construct(
        AttendanceReportService $attendanceReportService,
        AttendancePunchService $attendancePunchService,
        AttendanceQueryService $attendanceQueryService,
        UpcomingShiftService $upcomingShiftService
    ) {
        $this->attendanceReportService = $attendanceReportService;
        $this->attendancePunchService = $attendancePunchService;
        $this->attendanceQueryService = $attendanceQueryService;
        $this->upcomingShiftService = $upcomingShiftService;
    }

    /**
     * Narrow a users query to the people the actor may see: everyone for an attendance administrator,
     * otherwise their department scope.
     */
    private function scopeEmployeeList($query)
    {
        $actor = auth()->user();

        return $this->scope()->isAttendanceAdmin($actor) ? $query : $this->scope()->applyToUsers($query, $actor);
    }

    private function scope(): DepartmentScope
    {
        return app(DepartmentScope::class);
    }

    /**
     * The actor's visible employee ids for service-layer filters: NULL = unrestricted
     * (global), an array = restricted (empty = nobody). Fails closed.
     *
     * @return array<int, string>|null
     */
    private function visibleEmployeeIds(User $actor): ?array
    {
        return $this->scope()->visibleEmployeeIds($actor);
    }

    /** whereIn() input that keeps "empty scope" from meaning "no filter". */
    private function idFilter(array $ids): array
    {
        return $ids === [] ? ['__NONE__'] : $ids;
    }

    /**
     * Abort 403 unless the actor may operate on this employee's attendance
     * (own department(s) / reporting subtree; never oneself, never another department).
     */
    private function assertMayActOn(string $employeeId): void
    {
        if (! $this->mayActOnAttendanceOf($employeeId)) {
            abort(403, 'You do not have access to this employee.');
        }

        // Own attendance: reachable only through the governed exception (access.self-administration) or as a
        // global attendance admin - the former is logged and announced to the global admins.
        $actor = Auth::user();
        if ($actor && (string) $actor->getKey() === $employeeId && ! $this->scope()->isGlobal($actor)) {
            app(SelfAdministration::class)->record(
                $actor,
                'attendance.'.(request()->route()?->getName() ?? 'action'),
                'acted on his own attendance ('.(request()->input('date') ?? 'record').')',
                'attendance',
                $employeeId,
            );
        }
    }

    /**
     * The ONE rule behind both the write guards and the per-row `can_act` flag the attendance UI
     * renders, so a button is never offered that the server would refuse: global attendance admins
     * act on anyone; everyone else only on an in-scope employee they OUTRANK - never on themselves
     * (separation of duties), never out of scope, never on a peer or superior.
     */
    private function mayActOnAttendanceOf(string $employeeId): bool
    {
        $actor = Auth::user();
        if (! $actor) {
            return false;
        }

        return $this->scope()->isGlobal($actor) || $this->scope()->canManage($actor, $employeeId);
    }

    /** Add `can_act` to a serialized user/row array keyed by employee id. */
    private function withCanAct(array $row, ?string $employeeId): array
    {
        $row['can_act'] = $employeeId !== null && $employeeId !== '' && $this->mayActOnAttendanceOf($employeeId);

        return $row;
    }

    public function indexUnified(): Response
    {
        $user = Auth::user();
        $scope = $this->scope();

        $departmentsQuery = Department::active();
        $employeesQuery = User::role('Employee')
            ->select('employee_id as id', 'employee_id', 'name', 'department_id', 'designation_id')
            ->orderBy('name');

        $designationsQuery = Designation::select('id', 'title', 'department_id')->orderBy('title');

        if (! $scope->isGlobal($user)) {
            $managed = $scope->managedDepartmentIds($user);
            $departmentsQuery->whereIn('id', $managed);
            $scope->applyToUsers($employeesQuery, $user);
            $designationsQuery->whereIn('department_id', $managed);
        }

        return Inertia::render('Attendance/AttendancePage', [
            'title' => 'Attendance',
            'attendanceSettings' => AttendanceSetting::first(),
            'attendanceTypes' => AttendanceType::with(['biometricDevices:id,name,serial_number,location'])->get(),
            'departments' => $departmentsQuery->get(['id', 'name']),
            // Map to plain arrays so Inertia serialization does not invoke the models'
            // toArray() overrides/appended accessors (e.g. Designation appends department_name,
            // which lazy-loads `department` and 500s under preventLazyLoading in dev / N+1s in prod).
            'employees' => $employeesQuery->get()
                ->map(fn ($u) => [
                    'id' => $u->id,
                    'name' => $u->name,
                    'department_id' => $u->department_id,
                    'designation_id' => $u->designation_id,
                ])
                ->values(),
            'designations' => $designationsQuery->get()
                ->map(fn ($d) => ['id' => $d->id, 'title' => $d->title])
                ->values(),
            // Biometric Devices tab
            'devices' => BiometricDevice::all(),
            'biometricEmployees' => $this->biometricRoster($user),
        ]);
    }

    /**
     * Roster for the Biometric Devices tab's unknown-punch "link to employee"
     * picker, in the shape BiometricDeviceController::index() publishes.
     *
     * ── Why not reuse the `employees` prop above ─────────────────────────────
     * It is the wrong set and the wrong columns. That prop is scoped to the
     * Employee role and, for a non-global user, to their own department, because
     * it feeds the roster and shift-assignment pickers. This one resolves a
     * device PIN that arrived attached to nobody, and a PIN belongs to whoever
     * holds it — a manager, an admin, someone whose role was changed after
     * enrolment. Narrowing it would make some unknown punches permanently
     * unlinkable with no visible reason. It also needs `employee_id`, which is
     * the number printed against the device PIN and the only thing an admin can
     * match a stray punch on; the other prop does not carry it.
     *
     * ── Why it is gated ─────────────────────────────────────────────────────
     * This page already ships a large prop set — attendanceTypes with their
     * device relations, every department, every designation, every biometric
     * device, and a full employee list for the roster tab. A second, unscoped
     * roster on every load would put two copies of the staff list on the wire
     * for people who cannot even see the tab that uses one of them.
     *
     * `attendance.settings` is exactly the gate the Biometric Devices tab
     * itself is behind (see the tab list in AttendancePage.jsx and the route
     * middleware), so anyone who is sent this can open the picker, and anyone
     * who is not could never have used it. Non-admins get an empty array — the
     * same value the page passed unconditionally before — and BiometricPanel's
     * own fetch-the-roster fallback still covers them if a tab is ever ungated.
     */
    private function biometricRoster(?User $user): Collection
    {
        if (! $user || ! $user->can('attendance.settings')) {
            return collect();
        }

        return User::select('employee_id as id', 'name', 'employee_id')
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get();
    }

    public function index1(): Response
    {
        return $this->indexUnified();
    }

    public function index2(): Response
    {
        return Inertia::render('AttendanceEmployee', [
            'title' => 'My Attendance',
            // Map to plain arrays so Inertia serialization does not invoke the models'
            // toArray() overrides/appended accessors (e.g. Designation appends department_name,
            // which lazy-loads `department` and 500s under preventLazyLoading in dev / N+1s in prod).
            // Only the people the actor may see (attendance administrators are company-wide).
            'employees' => $this->scopeEmployeeList(User::role('Employee', 'web')
                ->select('employee_id as id', 'employee_id', 'name', 'department_id', 'designation_id')
                ->orderBy('name'))
                ->get()
                ->map(fn ($u) => [
                    'id' => $u->id,
                    'name' => $u->name,
                    'department_id' => $u->department_id,
                    'designation_id' => $u->designation_id,
                ])
                ->values(),
        ]);
    }

    public function index3(): Response
    {
        return $this->indexUnified();
    }

    public function paginate(Request $request): JsonResponse
    {
        try {
            $user = Auth::user();
            $employeeIds = $this->visibleEmployeeIds($user);

            $perPage = (int) $request->get('per_page', $request->get('perPage', 20));
            $page = (int) $request->get('page', 1);
            $employee = $request->get('employee');
            $currentMonth = (int) $request->get('currentMonth');
            $currentYear = (int) $request->get('currentYear');
            $departmentId = $request->get('department_id') ? (int) $request->get('department_id') : null;

            $users = $this->attendanceReportService->getEmployeeUsersWithAttendanceAndLeaves($currentYear, $currentMonth, $departmentId, null, null, null, $employeeIds);
            $leaveTypes = LeaveSetting::all();
            $holidays = $this->attendanceReportService->getHolidaysForMonth($currentYear, $currentMonth);
            $leaveCountsArray = $this->attendanceReportService->getLeaveCountsArray($currentYear, $currentMonth);

            // Map user data to attendance
            $attendances = $users->map(function ($user) use ($currentYear, $currentMonth, $holidays, $leaveTypes) {
                return $this->attendanceReportService->getUserAttendanceData($user, $currentYear, $currentMonth, $holidays, $leaveTypes);
            });

            // Filter first (before pagination)
            if (! empty($employee)) {
                $attendances = $attendances->filter(function ($attendance) use ($employee) {
                    return stripos($attendance['name'], $employee) !== false;
                });
                $page = 1; // Reset page if filtered
            }

            // Preserving the designation hierarchy sorting order from service
            $sortedAttendances = $attendances->values();
            $total = $sortedAttendances->count();
            $lastPage = ceil($total / $perPage);
            $paginated = $sortedAttendances->slice(($page - 1) * $perPage, $perPage)->values();

            return response()->json([
                'data' => $paginated,
                'total' => $total,
                'page' => $page,
                'last_page' => $lastPage,
                'leaveTypes' => $leaveTypes,
                'leaveCounts' => $leaveCountsArray,
                'settings' => AttendanceSetting::first(),
            ]);
        } catch (\Exception $e) {
            Log::error('Error in paginate method: '.$e->getMessage());

            return response()->json(['error' => 'An error occurred while fetching attendance data.'], 500);
        }
    }

    /**
     * Resolve the authenticated user's shift for today: the rostered shift if one
     * is assigned, otherwise the company default office hours (or a day off).
     */
    public function todaySchedule(Request $request): JsonResponse
    {
        $user = Auth::user();
        if (! $user) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }

        $date = Carbon::today();
        $schedule = app(ScheduleResolver::class)->resolve($user->id, $date);
        $shift = app(RosterService::class)->resolveShift($user->id, $date);

        if (! $schedule->isWorkingDay) {
            return response()->json([
                'is_working' => false,
                'label' => AttendanceSymbol::TERM_DAY_OFF,
                'source' => 'roster',
            ]);
        }

        $rostered = $shift !== null;

        return response()->json([
            'is_working' => true,
            'start' => $schedule->start->format('g:i A'),
            'end' => $schedule->end->format('g:i A'),
            'label' => $rostered ? ($shift->name ?: 'Rostered shift') : 'Company office hours',
            'source' => $rostered ? 'roster' : 'default',
        ]);
    }

    public function updateAttendance(Request $request): JsonResponse
    {
        try {
            // Validate the incoming request data
            $validatedData = $request->validate([
                'user_id' => 'required|integer',
                'date' => 'required|date',
                'symbol' => 'required|string|max:255',
            ]);

            $userId = $validatedData['user_id'];
            $date = $validatedData['date'];
            $symbol = $validatedData['symbol'];

            // Check if the attendance record already exists
            $attendance = Attendance::where('user_id', $userId)->whereDate('date', $date)->first();

            // If the record doesn't exist, create a new one
            if (! $attendance) {
                $attendance = new Attendance;
                $attendance->user_id = $userId;
                $attendance->date = $date;
            }

            $attendance->symbol = $symbol;
            $attendance->save();

            return response()->json(['message' => 'Attendance updated successfully']);
        } catch (\Exception $e) {
            return response()->json(['error' => $this->safeExceptionMessage($e, 'Failed to update attendance.')], 500);
        }
    }

    public function punch(Request $request)
    {
        $user = Auth::user();

        // 1. Resolve the effective SET of allowed attendance methods (override → location).
        $attendanceTypes = $user->resolvedAttendanceTypes();

        if ($attendanceTypes->isEmpty()) {
            return response()->json([
                'status' => 'error',
                'message' => User::CHECKIN_NOT_SET_UP_MESSAGE,
            ], 422);
        }

        // 2. Multi-method validation: punch is valid if ANY allowed method validates.
        $validation = $this->validateAnyAttendanceType($attendanceTypes, $request);
        if ($validation['status'] === 'error') {
            return response()->json($validation, $validation['code']);
        }

        // 3. Process the punch using the service
        $result = $this->attendancePunchService->processPunch($user, $request);

        if ($result['status'] === 'error') {
            return response()->json($result, $result['code']);
        }

        return response()->json($result);
    }

    /**
     * Validate attendance based on type configuration
     */
    /**
     * Multi-method (OR) validation: succeeds on the first attendance type that validates.
     * If all fail, returns the most relevant error (highest non-422 code, else last).
     */
    private function validateAnyAttendanceType($attendanceTypes, Request $request)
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

        // Prefer a meaningful failure (e.g. 403 device/location) over a generic 422.
        usort($errors, fn ($a, $b) => ($b['code'] ?? 0) <=> ($a['code'] ?? 0));

        return $errors[0];
    }

    private function validateAttendanceType($attendanceType, Request $request)
    {
        try {
            $validator = AttendanceValidatorFactory::create($attendanceType, $request);

            return $validator->validate();
        } catch (\InvalidArgumentException $e) {
            return [
                'status' => 'error',
                'message' => 'Invalid attendance type configuration: '.$e->getMessage(),
                'code' => 422,
            ];
        } catch (\Exception $e) {
            Log::error('Attendance validation error: '.$e->getMessage());

            return [
                'status' => 'error',
                'message' => 'Validation failed. Please try again.',
                'code' => 500,
            ];
        }
    }

    public function getUserLocationsForDate(Request $request): JsonResponse
    {
        try {
            $selectedDate = Carbon::parse($request->query('date'))->format('Y-m-d');
            $locations = $this->attendanceQueryService->getUserLocationsForDate($selectedDate);

            // The service returns every employee's punches for the day; keep only the
            // ones the actor may see (fails closed for non-global actors).
            $visible = $this->visibleEmployeeIds(Auth::user());
            if ($visible !== null) {
                $locations = collect($locations)
                    ->filter(fn ($row) => in_array((string) ($row['employee_id'] ?? ''), $visible, true))
                    ->values()
                    ->all();
            }

            $attendanceTypeConfigs = AttendanceType::all()->map(function ($type) {
                return [
                    'id' => $type->id,
                    'name' => $type->name,
                    'slug' => $type->slug,
                    'base_slug' => preg_replace('/_\d+$/', '', (string) $type->slug),
                    'config' => $type->config ?? [],
                ];
            });

            $payload = [
                'success' => true,
                'locations' => $locations,
                'attendance_type_configs' => $attendanceTypeConfigs,
            ];
            // Opt-in (the web timesheet map draws the corridor behind the punches); other callers get the same body as before.
            if ($request->boolean('with_alignment')) {
                $payload['alignment'] = app(MapLayerRegistry::class)->alignmentPayload();
            }

            return response()->json($payload);
        } catch (HttpException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to get user locations: '.$e->getMessage());

            return response()->json(['error' => 'Failed to retrieve locations.'], 500);
        }
    }

    public function getCurrentUserPunch(): JsonResponse
    {
        try {
            $userId = Auth::user()?->employee_id ?? Auth::id();
            $data = $this->attendanceQueryService->getTodayAttendance($userId);

            return response()->json($data);
        } catch (\Exception $e) {
            Log::error('Failed to get current user punch: '.$e->getMessage());

            return response()->json(['error' => 'Failed to retrieve today\'s punch data.'], 500);
        }
    }

    public function getAllUsersAttendanceForDate(Request $request): JsonResponse
    {
        try {
            $selectedDate = $request->query('date', now()->toDateString());
            $page = (int) $request->query('page', 1);
            $perPage = (int) $request->query('per_page', $request->query('perPage', 20));
            $employeeKeyword = trim((string) $request->query('employee', ''));

            $user = Auth::user();

            $usersWithAttendanceQuery = User::query()
                ->whereHas('roles', function ($query) {
                    $query->where('name', 'Employee');
                })
                ->whereHas('attendances', function ($query) use ($selectedDate) {
                    $query->where(fn ($q) => $q->whereNotNull('punchin')->orWhere('symbol', AttendanceSymbol::PRESENT))
                        ->where('policy_status', '!=', 'rejected')
                        ->whereDate('date', $selectedDate);
                });

            // Non-global actors are confined to their managed departments / reporting
            // subtree / self (fails closed); a requested department only narrows further.
            $this->scope()->applyToUsers($usersWithAttendanceQuery, $user);

            $requestedDeptId = $request->query('department_id');
            if ($requestedDeptId !== null && $requestedDeptId !== '') {
                $usersWithAttendanceQuery->where('department_id', (int) $requestedDeptId);
            }

            $requestedDesigId = $request->query('designation_id');
            if ($requestedDesigId !== null && $requestedDesigId !== '') {
                $usersWithAttendanceQuery->where('designation_id', (int) $requestedDesigId);
            }

            if ($employeeKeyword !== '') {
                $usersWithAttendanceQuery->where(function ($query) use ($employeeKeyword) {
                    $query->where('name', 'like', '%'.$employeeKeyword.'%')
                        ->orWhere('employee_id', 'like', '%'.$employeeKeyword.'%');
                });
            }

            $usersWithAttendance = $usersWithAttendanceQuery->get();
            $paginatedUsers = $usersWithAttendance->forPage($page, $perPage)->values();
            $userIds = $paginatedUsers->pluck('id')->all();

            $attendanceRecords = Attendance::query()
                ->with(['user.designation'])
                ->where(fn ($q) => $q->whereNotNull('punchin')->orWhere('symbol', AttendanceSymbol::PRESENT))
                ->where('policy_status', '!=', 'rejected')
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
                    'can_act' => $this->mayActOnAttendanceOf((string) ($user?->employee_id ?? '')),
                    'user_id' => (string) ($user?->id ?? ''),
                    'user' => [
                        'id' => (string) ($user?->id ?? ''),
                        'name' => $user?->name,
                        'employee_id' => $user?->employee_id,
                        'phone' => $user?->phone,
                        'profile_image' => $user?->profile_image,
                        'profile_image_url' => $user?->profile_image_url,
                        'designation' => [
                            'id' => $user?->designation_id ? (int) $user->designation_id : null,
                            'title' => $user?->designation?->title,
                        ],
                    ],
                    'date' => $firstRecord?->date,
                    'punchin_time' => $firstPunch?->punchin,
                    'punchin_id' => $firstPunch?->id,
                    'punchout_time' => $lastCompletePunch?->punchout,
                    'punchout_id' => $sortedPunches->last()?->id,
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

            return response()->json([
                'attendances' => $attendances,
                'total' => $totalUsers,
                'last_page' => $lastPage,
                'current_page' => $page,
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to get all users attendance: '.$e->getMessage());

            return response()->json(['error' => 'Failed to retrieve daily timesheet.'], 500);
        }
    }

    public function getCurrentUserAttendanceForDate(Request $request): JsonResponse
    {
        try {
            $date = $request->query('date', now()->toDateString());
            $userId = (string) Auth::id();

            $page = (int) $request->query('page', 1);
            $perPage = (int) $request->query('perPage', 10);

            $filters = [
                'page' => $page,
                'per_page' => $perPage,
                'date' => $date,
                'scope' => 'self',
                'currentMonth' => $request->query('currentMonth'),
                'currentYear' => $request->query('currentYear'),
                'employee' => $request->query('employee'),
            ];

            $result = $this->attendanceQueryService->getAttendanceHistory($userId, $filters);

            return response()->json([
                'attendances' => $result['attendances'] ?? [],
                'total' => $result['pagination']['total'] ?? count($result['attendances'] ?? []),
                'current_page' => $result['pagination']['current_page'] ?? $page,
                'last_page' => $result['pagination']['last_page'] ?? 1,
                'per_page' => $result['pagination']['per_page'] ?? $perPage,
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to get current user attendance for date: '.$e->getMessage());

            return response()->json(['error' => 'Failed to retrieve attendance record.'], 500);
        }
    }

    public function getClientIp(Request $request): JsonResponse
    {
        return response()->json([
            'ip' => $request->ip(),
        ]);
    }

    public function getPresentUsersForDate(Request $request): JsonResponse
    {
        try {
            $date = $request->query('date', now()->toDateString());
            $user = Auth::user();

            $filters = [];
            $employeeIds = $this->visibleEmployeeIds($user);
            if ($employeeIds !== null) {
                $filters['team_member_ids'] = $employeeIds;
            }

            $users = $this->attendanceQueryService->getPresentUsersForDate($date, $filters);

            return response()->json([
                'users' => $users,
                'count' => count($users),
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to get present users: '.$e->getMessage());

            return response()->json(['error' => 'Failed to retrieve present employees.'], 500);
        }
    }

    public function getAbsentUsersForDate(Request $request): JsonResponse
    {
        try {
            $date = $request->query('date', now()->toDateString());
            $employeeKeyword = trim((string) $request->query('employee', ''));

            $user = Auth::user();

            $allUsersQuery = User::query()
                ->whereHas('roles', function ($query) {
                    $query->where('name', 'Employee');
                });

            $this->scope()->applyToUsers($allUsersQuery, $user);

            if ($employeeKeyword !== '') {
                $allUsersQuery->where(function ($query) use ($employeeKeyword) {
                    $query->where('name', 'like', '%'.$employeeKeyword.'%')
                        ->orWhere('employee_id', 'like', '%'.$employeeKeyword.'%');
                });
            }

            $allUsers = $allUsersQuery->get();

            $presentUserIdsQuery = User::query()
                ->whereHas('roles', function ($query) {
                    $query->where('name', 'Employee');
                })
                ->whereHas('attendances', function ($query) use ($date) {
                    $query->where(fn ($q) => $q->whereNotNull('punchin')->orWhere('symbol', AttendanceSymbol::PRESENT))
                        ->where('policy_status', '!=', 'rejected')
                        ->whereDate('date', $date);
                });

            $this->scope()->applyToUsers($presentUserIdsQuery, $user);

            $presentUserIds = $presentUserIdsQuery->pluck('employee_id');

            $absentUsers = $allUsers->filter(function (User $user) use ($presentUserIds) {
                return ! $presentUserIds->contains($user->id);
            })->values();

            $parsedDate = Carbon::parse($date);

            // The upcoming / absent / off split lives in the service so the web and
            // the mobile API cannot drift apart again.
            $partition = $this->upcomingShiftService->partition($parsedDate, $allUsers, $absentUsers);

            $upcomingUsers = $partition['upcoming'];
            $absentUsers = $partition['absent'];
            $offUsers = $partition['off'];

            $absentUserIds = $absentUsers->pluck('id')->all();

            $leaveUserColumn = null;
            if (Schema::hasColumn('leaves', 'user_id')) {
                $leaveUserColumn = 'user_id';
            } elseif (Schema::hasColumn('leaves', 'user')) {
                $leaveUserColumn = 'user';
            } elseif (Schema::hasColumn('leaves', 'employee_id')) {
                $leaveUserColumn = 'employee_id';
            }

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
                    ->whereDate('leaves.from_date', '<=', $date)
                    ->whereDate('leaves.to_date', '>=', $date)
                    ->whereIn("leaves.{$leaveUserColumn}", $absentUserIds)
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

            $absenceStreaks = [];
            if (Schema::hasTable('absence_cases') && $absentUsers->isNotEmpty()) {
                $employeeIds = $absentUsers->pluck('employee_id')->filter()->all();
                if (! empty($employeeIds)) {
                    $absenceStreaks = AbsenceCase::whereIn('user_id', $employeeIds)
                        ->whereNotIn('stage', [AbsenceCase::STAGE_RETURNED, AbsenceCase::STAGE_ABSCONDED])
                        ->get()
                        ->keyBy('user_id');
                }
            }

            $serializedAbsentUsers = $absentUsers->map(function (User $user) use ($absenceStreaks) {
                $case = $absenceStreaks[$user->employee_id] ?? null;

                return [
                    'id' => (string) $user->id,
                    'can_act' => $this->mayActOnAttendanceOf((string) $user->employee_id),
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
                    'streak_days' => $case ? $case->streak_days : 1,
                    'absence_stage' => $case ? $case->stage : null,
                    'absence_case_id' => $case ? $case->id : null,
                ];
            })->values();

            $serializedOffUsers = $offUsers->map(function (User $user) {
                return [
                    'id' => (string) $user->id,
                    'can_act' => $this->mayActOnAttendanceOf((string) $user->employee_id),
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
                    'id' => (string) $user->id,
                    'can_act' => $this->mayActOnAttendanceOf((string) $user->employee_id),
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
                ];
            })->values();

            return response()->json([
                'absent_users' => $serializedAbsentUsers,
                'off_users' => $serializedOffUsers,
                'upcoming_users' => $serializedUpcomingUsers,
                'upcoming_visible' => $this->upcomingShiftService->isVisibleFor($parsedDate),
                'leaves' => $leaves,
                'total_absent' => $serializedAbsentUsers->count(),
                'total_off' => $serializedOffUsers->count(),
                'total_upcoming' => $serializedUpcomingUsers->count(),
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to get absent users: '.$e->getMessage());

            return response()->json(['error' => 'Failed to retrieve absent employees.'], 500);
        }
    }

    public function getMonthlyAttendanceStats(Request $request): JsonResponse
    {
        try {
            $currentMonth = (int) $request->get('currentMonth', now()->month);
            $currentYear = (int) $request->get('currentYear', now()->year);
            $userId = $request->get('userId') ? (string) $request->get('userId') : null;
            $routeName = $request->route()?->getName();
            if ($routeName === 'attendance.myMonthlyStats' || ! Auth::user()->can('attendance.view')) {
                $userId = Auth::id();
            }
            $isGlobalScope = $userId === null;

            // Another employee's stats need that employee to be in the actor's scope.
            if ($userId !== null && (string) $userId !== (string) Auth::id()) {
                $this->assertMayActOn((string) $userId);
            }

            $stats = $this->attendanceReportService->calculateMonthlyStats(
                $currentMonth, $currentYear, $isGlobalScope, $userId, false, null,
                $isGlobalScope ? $this->visibleEmployeeIds(Auth::user()) : null
            );

            // My Attendance: the approved overtime of the month, hourly claims in hours and day claims in days.
            if ($userId !== null) {
                $from = Carbon::create($currentYear, $currentMonth, 1)->startOfDay();
                $stats['overtime'] = app(OvertimeTotals::class)->forEmployee((string) $userId, $from, $from->copy()->endOfMonth());
            }

            return response()->json([
                'stats' => $stats,
                'data' => $stats,
            ]);
        } catch (HttpException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to get monthly attendance stats: '.$e->getMessage());

            return response()->json(['error' => 'Failed to calculate monthly statistics.'], 500);
        }
    }

    /**
     * Monthly attendance analytics: the headline stats plus daily, department,
     * weekday, punctuality and watch-list breakdowns, and last month's rate for
     * comparison. Team scope needs attendance.view; everyone else sees only
     * their own month (no department or named lists).
     */
    public function getMonthlyAttendanceAnalytics(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'month' => ['nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'department_id' => 'nullable|integer|exists:departments,id',
            'scope' => 'nullable|in:team,self',
        ]);

        try {
            $user = Auth::user();
            $month = Carbon::createFromFormat('Y-m', $validated['month'] ?? now()->format('Y-m'))->startOfMonth();

            $canTeam = $user->can('attendance.view');
            $isGlobalScope = $canTeam && ($validated['scope'] ?? 'team') === 'team';

            // Non-global actors are confined to their managed departments / reporting
            // subtree / self; a single managed department is pinned (locked in the UI).
            $departmentId = $validated['department_id'] ?? null;
            $employeeIds = $this->visibleEmployeeIds($user);
            $isScoped = $employeeIds !== null;
            if ($isGlobalScope && $isScoped) {
                $managed = $this->scope()->managedDepartmentIds($user);
                if (count($managed) === 1) {
                    $departmentId = $managed[0];
                }
            }

            $stats = $this->attendanceReportService->calculateMonthlyStats(
                (int) $month->month, (int) $month->year, $isGlobalScope,
                $isGlobalScope ? null : (string) $user->employee_id, true, $departmentId, $employeeIds
            );

            $previous = $month->copy()->subMonthNoOverflow();
            $previousStats = $this->attendanceReportService->calculateMonthlyStats(
                (int) $previous->month, (int) $previous->year, $isGlobalScope,
                $isGlobalScope ? null : (string) $user->employee_id, true, $departmentId, $employeeIds
            );

            $stats['comparison'] = [
                'month' => $previous->format('F Y'),
                // Same on-schedule definition as this month's rate.
                'rate' => $previousStats['breakdown']['rate']['scheduled'],
                'percentage' => $previousStats['attendance']['percentage'],
                'lateArrivals' => $previousStats['attendance']['lateArrivals'],
                'absent' => $previousStats['attendance']['absent'],
            ];
            $stats['meta']['scope'] = $isGlobalScope ? 'team' : 'self';
            $stats['meta']['canViewTeam'] = $canTeam;
            $stats['meta']['departmentId'] = $departmentId;
            $stats['meta']['departmentLocked'] = $isGlobalScope && $isScoped && count($this->scope()->managedDepartmentIds($user)) === 1;

            return response()->json(['data' => $stats]);
        } catch (\Exception $e) {
            Log::error('Failed to build attendance analytics: '.$e->getMessage());

            return response()->json(['error' => 'Failed to build attendance analytics.'], 500);
        }
    }

    public function getDailyOverviewStats(Request $request): JsonResponse
    {
        try {
            $date = $request->query('date', now()->toDateString());
            $departmentId = $request->query('department_id') ? (int) $request->query('department_id') : null;

            $user = Auth::user();
            $employeeIds = $this->visibleEmployeeIds($user);

            $employeesQuery = User::query()->whereHas('roles', function ($q) {
                $q->where('name', 'Employee');
            });
            if ($employeeIds !== null) {
                $employeesQuery->whereIn('employee_id', $this->idFilter($employeeIds));
            }
            if ($departmentId) {
                $employeesQuery->where('department_id', $departmentId);
            }
            $employees = $employeesQuery->get();
            $totalEmployees = $employees->count();

            $attendanceQuery = Attendance::whereDate('date', $date)
                ->where(fn ($q) => $q->whereNotNull('punchin')->orWhere('symbol', AttendanceSymbol::PRESENT))
                ->where('policy_status', '!=', 'rejected');
            if ($employeeIds !== null) {
                $attendanceQuery->whereIn('user_id', $this->idFilter($employeeIds));
            }
            if ($departmentId) {
                $attendanceQuery->whereHas('user', function ($q) use ($departmentId) {
                    $q->where('department_id', $departmentId);
                });
            }
            $dayPunches = $attendanceQuery->get()->groupBy('user_id');

            $presentUsersIds = $dayPunches->keys();
            $presentCount = $presentUsersIds->count();

            $statusService = app(AttendanceStatusService::class);
            $resolver = app(ScheduleResolver::class);

            $lateCount = 0;
            foreach ($dayPunches as $userId => $punches) {
                $shift = $resolver->resolve((string) $userId, Carbon::parse($date));
                $day = $statusService->resolve($punches, $shift);
                if ($day->late_minutes > 0) {
                    $lateCount++;
                }
            }

            $onLeaveUserIds = collect();
            if (Schema::hasTable('leaves')) {
                $leaveUserColumn = Schema::hasColumn('leaves', 'user_id') ? 'user_id' : 'employee_id';
                $onLeaveQuery = DB::table('leaves')
                    ->whereDate('from_date', '<=', $date)
                    ->whereDate('to_date', '>=', $date)
                    ->whereRaw('LOWER(status) = ?', ['approved']);

                if ($employeeIds !== null) {
                    $onLeaveQuery->whereIn('leaves.'.$leaveUserColumn, $this->idFilter($employeeIds));
                }

                if ($departmentId) {
                    $onLeaveQuery->join('users', 'leaves.'.$leaveUserColumn, '=', 'users.employee_id')
                        ->where('users.department_id', $departmentId);
                    $onLeaveUserIds = $onLeaveQuery->pluck('leaves.'.$leaveUserColumn)->unique();
                } else {
                    $onLeaveUserIds = $onLeaveQuery->pluck($leaveUserColumn)->unique();
                }
            }
            $onLeaveCount = $onLeaveUserIds->count();

            $parsedDate = Carbon::parse($date);
            $now = Carbon::now();

            $absentCount = 0;
            // A company holiday is a rest day: nobody who did not punch is absent on it.
            $isHoliday = app(HolidayService::class)->isHoliday($parsedDate);
            // Potential absents: employees who are not present and not on leave
            $potentialAbsents = $employees->filter(function ($user) use ($presentUsersIds, $onLeaveUserIds) {
                return ! $presentUsersIds->contains($user->id) && ! $onLeaveUserIds->contains($user->id);
            });

            foreach ($isHoliday ? [] : $potentialAbsents as $user) {
                $schedule = $resolver->resolve($user->id, $parsedDate);
                if ($schedule->isWorkingDay) {
                    $isUpcoming = $parsedDate->isFuture() || ($parsedDate->isToday() && $now->lt($schedule->start));
                    if (! $isUpcoming) {
                        $absentCount++;
                    }
                }
            }

            return response()->json([
                'present' => $presentCount,
                'absent' => $absentCount,
                'late' => $lateCount,
                'on_leave' => $onLeaveCount,
                'total' => $totalEmployees,
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to get daily overview stats: '.$e->getMessage());

            return response()->json(['error' => 'Failed to calculate daily statistics.'], 500);
        }
    }

    public function checkForLocationUpdates($date)
    {
        try {
            $query = Attendance::whereDate('date', $date);
            // Change-detection must not reveal activity outside the actor's scope.
            $visible = $this->visibleEmployeeIds(Auth::user());
            if ($visible !== null) {
                $query->whereIn('user_id', $this->idFilter($visible));
            }
            $lastUpdate = $query->max('updated_at');
            $lastUpdateTime = $lastUpdate ? Carbon::parse($lastUpdate) : null;

            return response()->json([
                'success' => true,
                'has_updates' => $lastUpdate !== null,
                'last_updated' => $lastUpdateTime?->toIso8601String(),
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to check for location updates: '.$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Failed to check for location updates.',
            ], 500);
        }
    }

    /**
     * The frozen day-partition shape for the web daily timesheet, rendered from
     * the single AttendanceDayPartitionService definition so web and mobile show
     * identical, correct numbers. Department-scoped managers are pinned to their
     * own department, matching the daily-overview stats endpoint.
     */
    public function dayPartition(Request $request): JsonResponse
    {
        try {
            $validated = $request->validate([
                'date' => ['nullable', 'date_format:Y-m-d'],
                'department_id' => ['nullable', 'integer'],
                'designation_id' => ['nullable', 'integer'],
            ]);

            $date = (string) ($validated['date'] ?? now()->toDateString());
            $departmentId = isset($validated['department_id']) ? (int) $validated['department_id'] : null;
            $designationId = isset($validated['designation_id']) ? (int) $validated['designation_id'] : null;

            $data = app(AttendanceDayPartitionService::class)
                ->partition($date, $departmentId, $this->visibleEmployeeIds(Auth::user()), $designationId);

            // Per-row action flag (same rule the write routes enforce): no dead buttons.
            foreach (['present', 'absent', 'upcoming', 'off_leave'] as $bucket) {
                if (isset($data[$bucket]) && is_iterable($data[$bucket])) {
                    $data[$bucket] = collect($data[$bucket])->map(function ($row) {
                        $row['user'] = $this->withCanAct((array) ($row['user'] ?? []), (string) ($row['user']['employee_id'] ?? $row['user']['id'] ?? ''));

                        return $row;
                    })->values()->all();
                }
            }

            return response()->json($data);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to get attendance day partition: '.$e->getMessage());

            return response()->json(['error' => 'Failed to retrieve attendance day partition.'], 500);
        }
    }

    public function markAsPresent(Request $request): JsonResponse
    {
        try {
            $validated = $request->validate([
                'user_id' => 'required|exists:users,employee_id',
                'date' => 'required|date',
            ]);

            $this->assertMayActOn((string) $validated['user_id']);

            // Shift-based, idempotent, audited — the ONE definition, shared with
            // the mobile mark-present parity endpoint.
            $attendance = app(AttendanceDayPartitionService::class)
                ->markPresent((string) $validated['user_id'], (string) $validated['date'], $request);

            return response()->json([
                'success' => true,
                'message' => 'Employee marked as present successfully',
                'attendance' => $attendance,
            ]);
        } catch (HttpException $e) {
            throw $e;
        } catch (ValidationException|AuthorizationException|HttpExceptionInterface $e) {
            // A refused or invalid request answers 4xx — never a generic 500.
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to mark user as present: '.$e->getMessage());

            return response()->json(['error' => 'Failed to mark present.'], 500);
        }
    }

    public function bulkMarkAsPresent(Request $request): JsonResponse
    {
        try {
            $validated = $request->validate([
                'user_ids' => 'required|array',
                'user_ids.*' => 'exists:users,employee_id',
                'date' => 'required|date',
            ]);

            foreach ($validated['user_ids'] as $candidateId) {
                $this->assertMayActOn((string) $candidateId);
            }

            $date = Carbon::parse($validated['date'])->format('Y-m-d');

            // Shared, per-user shift-based mark-present (idempotent + audited).
            $partitionService = app(AttendanceDayPartitionService::class);
            $attendances = [];
            foreach ($validated['user_ids'] as $userId) {
                $attendances[] = $partitionService->markPresent((string) $userId, $date, $request);
            }

            return response()->json([
                'success' => true,
                'message' => 'Employees marked as present successfully',
                'count' => count($attendances),
            ]);
        } catch (HttpException $e) {
            throw $e;
        } catch (ValidationException|AuthorizationException|HttpExceptionInterface $e) {
            // A refused or invalid request answers 4xx — never a generic 500.
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to bulk mark as present: '.$e->getMessage());

            return response()->json(['error' => 'Failed to bulk mark present.'], 500);
        }
    }

    public function checkTimesheetUpdates($date, $month = null)
    {
        try {
            // Change-detection must not reveal activity outside the actor's scope.
            $visible = $this->visibleEmployeeIds(Auth::user());
            $scoped = fn () => Attendance::query()
                ->when($visible !== null, fn ($q) => $q->whereIn('user_id', $this->idFilter($visible)));

            $query = $scoped()->where(function ($window) use ($date, $month) {
                $window->whereDate('date', $date);

                if ($month) {
                    $year = (int) substr($month, 0, 4);
                    $monthNumber = (int) substr($month, 5, 2);

                    $window->orWhere(function ($orQuery) use ($year, $monthNumber) {
                        $orQuery->whereYear('date', $year)
                            ->whereMonth('date', $monthNumber);
                    });
                }
            });

            $lastUpdate = $query->max('updated_at');
            $hasRecords = $scoped()->whereDate('date', $date)->exists();

            return response()->json([
                'success' => true,
                'has_updates' => $lastUpdate !== null,
                'has_records' => $hasRecords,
                'last_updated' => $lastUpdate ? Carbon::parse($lastUpdate)->toIso8601String() : null,
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to check for timesheet updates: '.$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Failed to check for timesheet updates.',
            ], 500);
        }
    }

    public function exportDailyTimesheet(Request $request)
    {
        $type = $request->query('type', 'excel');

        if ($type === 'pdf') {
            return $this->exportPdf($request);
        }

        return $this->exportExcel($request);
    }

    public function exportMonthlyCalendar(Request $request)
    {
        return $this->dispatchRegisterExport($request, $request->query('type', 'excel') === 'pdf' ? 'pdf' : 'excel');
    }

    public function checkExportStatus($filename)
    {
        $exists = Storage::disk('public')->exists('exports/'.$filename);
        if ($exists) {
            return response()->json(['status' => 'ready', 'url' => asset('storage/exports/'.$filename)]);
        }

        return response()->json(['status' => 'processing'], 202);
    }

    public function exportExcel(Request $request)
    {
        try {
            $date = (string) $request->input('date', now()->toDateString());
            $filename = ReportStyle::filename('', 'Daily_Timesheet', Carbon::parse($date), null, 'xlsx');

            ExportAttendanceReport::dispatch('daily_excel', $date, null, Auth::id(), $filename);

            return response()->json([
                'success' => true,
                'queued' => true,
                'filename' => $filename,
                'download_url' => asset('storage/exports/'.$filename),
                'message' => 'Export job has been dispatched.',
            ]);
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
            $date = (string) $request->input('date', now()->toDateString());
            $filename = ReportStyle::filename('', 'Daily_Timesheet', Carbon::parse($date), null, 'pdf');

            ExportAttendanceReport::dispatch('daily_pdf', $date, null, Auth::id(), $filename);

            return response()->json([
                'success' => true,
                'queued' => true,
                'filename' => $filename,
                'download_url' => asset('storage/exports/'.$filename),
                'message' => 'Export job has been dispatched.',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'error' => 'PDF export failed.',
                'details' => $this->safeExceptionMessage($e, 'Export failed.'),
            ], 500);
        }
    }

    public function exportAdminExcel(Request $request)
    {
        return $this->dispatchRegisterExport($request, 'excel');
    }

    public function exportAdminPdf(Request $request)
    {
        return $this->dispatchRegisterExport($request, 'pdf');
    }

    /**
     * The attendance register export (Excel or PDF) for ANY date range: one register per department,
     * month sections inside the range. from/to default to the payroll cycle (26th to 25th); the old
     * `month=YYYY-MM` parameter still works and means that calendar month.
     */
    protected function dispatchRegisterExport(Request $request, string $format)
    {
        try {
            $legacyMonth = null;
            if ($request->filled('from') || $request->filled('to')) {
                $request->validate(['from' => 'required|date', 'to' => 'required|date']);
                $from = Carbon::parse($request->input('from'))->startOfDay();
                $to = Carbon::parse($request->input('to'))->startOfDay();
            } elseif ($request->filled('month')) {
                $request->validate(['month' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/']]);
                $legacyMonth = $request->input('month'); // the old monthly route: the job keeps its monthly_* type
                $from = Carbon::parse($legacyMonth.'-01')->startOfDay();
                $to = $from->copy()->endOfMonth()->startOfDay();
            } else {
                [$from, $to] = AttendanceRegisterService::payrollCycle();
            }
            if ($to->lt($from)) {
                [$from, $to] = [$to, $from];
            }
            $days = $from->diffInDays($to) + 1;
            $max = $format === 'pdf' ? AttendanceRegisterService::MAX_DAYS_PDF : AttendanceRegisterService::MAX_DAYS_EXCEL;
            if ($days > $max) {
                return response()->json(['error' => "A {$format} register covers at most {$max} days. Narrow the range.", 'details' => "Requested {$days} days."], 422);
            }

            // Only a department the requester can see may name the file; a wider scope gets a neutral name.
            $deptId = AttendanceRegisterService::visibleDepartment(
                $request->filled('department_id') ? (int) $request->input('department_id') : null,
                $this->visibleEmployeeIds(Auth::user())
            );
            $code = $deptId ? (Department::whereKey($deptId)->value('code') ?: '') : '';
            $ext = $format === 'pdf' ? 'pdf' : 'xlsx';
            $filename = ReportStyle::filename($code, 'Attendance_Register', $from, $to, $ext);

            // The queued job re-derives (and enforces) the actor's DepartmentScope from the requester id.
            ExportAttendanceReport::dispatch(
                ($legacyMonth ? 'monthly_' : 'register_').($format === 'pdf' ? 'pdf' : 'excel'), null, $legacyMonth, Auth::id(), $filename,
                array_filter(['from' => $from->toDateString(), 'to' => $to->toDateString(), 'department_id' => $deptId])
            );

            return response()->json([
                'success' => true,
                'queued' => true,
                'filename' => $filename,
                'download_url' => asset('storage/exports/'.$filename),
                'message' => 'Export job has been dispatched.',
            ]);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            return response()->json([
                'error' => ($format === 'pdf' ? 'PDF' : 'Excel').' export failed.',
                'details' => $this->safeExceptionMessage($e, 'Export failed.'),
            ], 500);
        }
    }

    public function exportAttendanceLog(Request $request)
    {
        try {
            $from = Carbon::parse($request->query('from', now()->toDateString()))->startOfDay();
            $to = Carbon::parse($request->query('to', now()->toDateString()))->startOfDay();
            if ($to->lt($from)) {
                [$from, $to] = [$to, $from];
            }

            $type = $request->query('type', 'excel') === 'pdf' ? 'pdf' : 'excel';

            if ($type === 'pdf' && $from->diffInDays($to) > 62) {
                return response()->json([
                    'error' => 'PDF export is limited to 62 days. Narrow the range or use Excel.',
                ], 422);
            }

            // The queued job re-derives (and enforces) the actor's scope from the requester id.
            $reqDeptId = AttendanceRegisterService::visibleDepartment(
                $request->query('department_id') ? (int) $request->query('department_id') : null,
                $this->visibleEmployeeIds(Auth::user())
            );

            $filters = array_filter([
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'employee' => $request->query('employee'),
                'department_id' => $reqDeptId,
                'designation_id' => $request->query('designation_id') ? (int) $request->query('designation_id') : null,
                'status' => $request->query('status'),
            ], fn ($v) => $v !== null && $v !== '');

            $ext = $type === 'pdf' ? 'pdf' : 'xlsx';
            $jobType = $type === 'pdf' ? 'range_pdf' : 'range_excel';
            $logCode = $reqDeptId ? (Department::whereKey($reqDeptId)->value('code') ?: '') : '';
            $filename = ReportStyle::filename($logCode, 'Attendance_Log', $from, $to, $ext);

            ExportAttendanceReport::dispatch($jobType, null, null, Auth::id(), $filename, $filters);

            return response()->json([
                'success' => true,
                'queued' => true,
                'filename' => $filename,
                'download_url' => asset('storage/exports/'.$filename),
                'message' => 'Export job has been dispatched.',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'error' => 'Attendance log export failed.',
                'details' => $this->safeExceptionMessage($e, 'Export failed.'),
            ], 500);
        }
    }

    public function updateAttendanceRecord(Request $request, $id): JsonResponse
    {
        $this->authorize('attendance.correct');

        try {
            $attendance = Attendance::findOrFail($id);
            $this->assertMayActOn((string) $attendance->user_id);

            $validated = $request->validate([
                'punchin' => 'nullable|date_format:Y-m-d H:i:s',
                'punchout' => 'nullable|date_format:Y-m-d H:i:s',
            ]);

            $punchinVal = array_key_exists('punchin', $validated) ? $validated['punchin'] : $attendance->punchin;
            $punchoutVal = array_key_exists('punchout', $validated) ? $validated['punchout'] : $attendance->punchout;

            if (! empty($punchinVal) && ! empty($punchoutVal)) {
                $punchin = Carbon::parse($punchinVal);
                $punchout = Carbon::parse($punchoutVal);
                if ($punchin->gte($punchout)) {
                    return response()->json([
                        'error' => 'Punch-in time must be before punch-out time',
                    ], 422);
                }
            }

            $audit = app(AttendanceAuditService::class);
            $before = $attendance->only(['punchin', 'punchout', 'symbol', 'date']);

            DB::transaction(function () use ($attendance, $validated, $audit, $before, $id, $request) {
                $attendance->update($validated);
                $audit->record('update', (int) $id, $before, $attendance->only(['punchin', 'punchout', 'symbol', 'date']), $request->input('reason'), $request);
            });

            return response()->json([
                'success' => true,
                'message' => 'Attendance record updated successfully',
                'attendance' => $attendance->fresh(['user']),
            ]);
        } catch (HttpException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Error updating attendance record', [
                'error' => $e->getMessage(),
                'attendance_id' => $id,
            ]);

            return response()->json([
                'error' => 'Failed to update attendance record',
            ], 500);
        }
    }

    public function addAttendanceRecord(Request $request): JsonResponse
    {
        $this->authorize('attendance.correct');

        try {
            $validated = $request->validate([
                'user_id' => 'required|exists:users,employee_id',
                'date' => 'required|date',
                'punchin' => 'nullable|date_format:Y-m-d H:i:s',
                'punchout' => 'nullable|date_format:Y-m-d H:i:s',
                'punchin_location' => 'nullable|array',
                'punchout_location' => 'nullable|array',
            ]);

            $this->assertMayActOn((string) $validated['user_id']);

            if (! empty($validated['punchin']) && ! empty($validated['punchout'])) {
                $punchin = Carbon::parse($validated['punchin']);
                $punchout = Carbon::parse($validated['punchout']);
                if ($punchin->gte($punchout)) {
                    return response()->json([
                        'error' => 'Punch-in time must be before punch-out time',
                    ], 422);
                }
            }

            $audit = app(AttendanceAuditService::class);
            $attendance = null;

            DB::transaction(function () use ($validated, $audit, $request, &$attendance) {
                $attendance = Attendance::create([
                    'user_id' => $validated['user_id'],
                    'date' => $validated['date'],
                    'punchin' => $validated['punchin'],
                    'punchout' => $validated['punchout'],
                    'punchin_location' => isset($validated['punchin_location']) ? json_encode($validated['punchin_location']) : null,
                    'punchout_location' => isset($validated['punchout_location']) ? json_encode($validated['punchout_location']) : null,
                ]);
                $audit->record('create', $attendance->id, null, $attendance->only(['punchin', 'punchout', 'symbol', 'date', 'user_id']), $request->input('reason'), $request);
            });

            return response()->json([
                'success' => true,
                'message' => 'Attendance record added successfully',
                'attendance' => $attendance->fresh(['user']),
            ], 201);
        } catch (HttpException $e) {
            throw $e;
        } catch (ValidationException|AuthorizationException|HttpExceptionInterface $e) {
            // A refused or invalid request answers 4xx — never a generic 500.
            throw $e;
        } catch (\Exception $e) {
            Log::error('Error adding attendance record', [
                'error' => $e->getMessage(),
                'request' => $request->all(),
            ]);

            return response()->json([
                'error' => 'Failed to add attendance record',
            ], 500);
        }
    }

    public function deleteAttendanceRecord(Request $request, $id): JsonResponse
    {
        $this->authorize('attendance.correct');

        try {
            $attendance = Attendance::findOrFail($id);
            $this->assertMayActOn((string) $attendance->user_id);
            $audit = app(AttendanceAuditService::class);
            $before = $attendance->only(['punchin', 'punchout', 'symbol', 'date', 'user_id']);

            DB::transaction(function () use ($attendance, $audit, $before, $id, $request) {
                $attendance->delete();
                $audit->record('delete', (int) $id, $before, null, $request->input('reason'), $request);
            });

            return response()->json([
                'success' => true,
                'message' => 'Attendance record deleted successfully',
            ]);
        } catch (HttpException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Error deleting attendance record', [
                'error' => $e->getMessage(),
                'attendance_id' => $id,
            ]);

            return response()->json([
                'error' => 'Failed to delete attendance record',
            ], 500);
        }
    }

    public function updateAttendanceStatus(Request $request, $id): JsonResponse
    {
        $this->authorize('attendance.correct');

        try {
            $attendance = Attendance::findOrFail($id);
            $this->assertMayActOn((string) $attendance->user_id);

            $validated = $request->validate([
                'symbol' => 'required|string|max:10',
            ]);

            $audit = app(AttendanceAuditService::class);
            $before = $attendance->only(['symbol', 'date', 'user_id']);

            DB::transaction(function () use ($attendance, $validated, $audit, $before, $id, $request) {
                $attendance->symbol = $validated['symbol'];
                $attendance->save();
                $audit->record('status', (int) $id, $before, $attendance->only(['symbol', 'date', 'user_id']), $request->input('reason'), $request);
            });

            return response()->json([
                'success' => true,
                'message' => 'Attendance status updated successfully',
                'attendance' => $attendance->fresh(['user']),
            ]);
        } catch (HttpException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Error updating attendance status', [
                'error' => $e->getMessage(),
                'attendance_id' => $id,
            ]);

            return response()->json([
                'error' => 'Failed to update attendance status',
            ], 500);
        }
    }

    public function getAttendanceLog(Request $request): JsonResponse
    {
        try {
            $from = Carbon::parse($request->query('from', now()->toDateString()))->startOfDay();
            $to = Carbon::parse($request->query('to', now()->toDateString()))->startOfDay();
            if ($to->lt($from)) {
                [$from, $to] = [$to, $from];
            }

            $page = max(1, (int) $request->query('page', 1));
            $perPage = max(1, (int) $request->query('perPage', 25));

            $filters = array_filter([
                'employee' => $request->query('employee'),
                'department_id' => $request->query('department_id') ? (int) $request->query('department_id') : null,
                'designation_id' => $request->query('designation_id') ? (int) $request->query('designation_id') : null,
                'status' => $request->query('status'),
            ], fn ($v) => $v !== null && $v !== '');

            $employeeIds = $this->visibleEmployeeIds(Auth::user());
            if ($employeeIds !== null) {
                $filters['team_member_ids'] = $employeeIds;
            }

            $rows = $this->attendanceReportService->getRangedAttendanceLog($from, $to, $filters);

            $total = count($rows);
            $lastPage = max(1, (int) ceil($total / $perPage));
            $slice = array_slice($rows, ($page - 1) * $perPage, $perPage);

            return response()->json([
                'rows' => array_values($slice),
                'total' => $total,
                'page' => $page,
                'per_page' => $perPage,
                'last_page' => $lastPage,
                'applied_filters' => array_merge(array_diff_key($filters, ['team_member_ids' => true]), [
                    'from' => $from->toDateString(),
                    'to' => $to->toDateString(),
                ]),
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to get attendance log: '.$e->getMessage());

            return response()->json(['error' => 'Failed to retrieve attendance log.'], 500);
        }
    }

    public function auditHistory(int $id): JsonResponse
    {
        $ownerId = Attendance::query()->whereKey($id)->value('user_id');
        // An audit trail outside the actor's reach reads exactly like one that does not exist.
        if ($ownerId !== null) {
            abort_unless($this->scope()->isGlobal(Auth::user()) || $this->scope()->canActOn(Auth::user(), (string) $ownerId), 404);
        } elseif (! $this->scope()->isGlobal(Auth::user())) {
            abort(404);
        }

        $logs = AttendanceAuditLog::with('actor:employee_id,name')
            ->where('attendance_id', $id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn ($log) => [
                'id' => $log->id,
                'action' => $log->action,
                'before' => $log->before,
                'after' => $log->after,
                'reason' => $log->reason,
                'ip' => $log->ip,
                'actor' => $log->actor ? ['id' => $log->actor->id, 'name' => $log->actor->name] : null,
                'created_at' => $log->created_at?->toIso8601String(),
            ]);

        return response()->json(['logs' => $logs]);
    }
}
