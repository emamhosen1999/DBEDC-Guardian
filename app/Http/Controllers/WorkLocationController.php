<?php

namespace App\Http\Controllers;

use App\Models\HRM\AttendanceType;
use App\Models\User;
use App\Models\WorkLocation;
use App\Services\Access\DepartmentScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class WorkLocationController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Employees/EmployeesPage', [
            'title' => 'Work Locations',
            'workLocations' => $this->locationsWithMeta(),
            'attendanceTypes' => AttendanceType::all(),
            // People only within the actor's scope (work locations themselves are company reference data).
            'users' => app(DepartmentScope::class)->applyToUsers(User::select('employee_id as id', 'employee_id', 'name', 'department_id', 'designation_id')->with('roles:id,name'), auth()->user())->get(),
        ]);
    }

    public function showWorkLocations(): Response
    {
        return Inertia::render('Employees/EmployeesPage', [
            'title' => 'Work Locations Management',
            'workLocations' => $this->locationsWithMeta(),
            'attendanceTypes' => AttendanceType::all(),
            // People only within the actor's scope (work locations themselves are company reference data).
            'users' => app(DepartmentScope::class)->applyToUsers(User::select('employee_id as id', 'employee_id', 'name', 'department_id', 'designation_id')->with('roles:id,name'), auth()->user())->get(),
        ]);
    }

    public function allWorkLocations(Request $request)
    {
        try {
            return response()->json([
                'work_locations' => $this->locationsWithMeta(),
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'error' => 'Failed to retrieve work locations',
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    public function show(WorkLocation $workLocation): JsonResponse
    {
        $workLocation->load([
            'attendanceType',
            'attendanceTypes:id,name,slug',
            'biometricDevices:id,name,serial_number',
        ])->loadCount('employees');

        return response()->json([
            'work_location' => $workLocation,
        ]);
    }

    public function addWorkLocation(Request $request)
    {
        try {
            $validatedData = $this->validatePayload($request);

            $location = WorkLocation::create($validatedData);
            $this->syncAttendanceTypes($location, $request);

            return response()->json([
                'message' => 'Work location added successfully',
                'work_locations' => $this->locationsWithMeta(),
            ], 201);
        } catch (ValidationException $e) {
            return response()->json(['error' => $e->errors()], 422);
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    public function updateWorkLocation(Request $request)
    {
        try {
            $request->validate(['id' => 'required|exists:work_locations,id']);
            $workLocation = WorkLocation::findOrFail($request->id);

            $validatedData = $this->validatePayload($request, $workLocation->id);
            $workLocation->update($validatedData);
            $this->syncAttendanceTypes($workLocation, $request);

            return response()->json([
                'message' => 'Work location updated successfully',
                'work_locations' => $this->locationsWithMeta(),
            ], 200);
        } catch (ValidationException $e) {
            return response()->json(['error' => $e->errors()], 422);
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    public function deleteWorkLocation(Request $request)
    {
        try {
            $request->validate([
                'id' => 'required|exists:work_locations,id',
            ], [
                'id.required' => 'Work location ID is required.',
                'id.exists' => 'Work location not found.',
            ]);

            $workLocation = WorkLocation::withCount('employees')->findOrFail($request->id);

            // Dependency guard: never silently orphan assigned employees.
            if ($workLocation->employees_count > 0) {
                return response()->json([
                    'error' => 'work_location_in_use',
                    'message' => "This location has {$workLocation->employees_count} assigned employee(s). Reassign them before deleting.",
                ], 409);
            }

            $workLocation->delete();

            return response()->json([
                'message' => 'Work location deleted successfully',
                'work_locations' => $this->locationsWithMeta(),
            ], 200);
        } catch (ValidationException $e) {
            return response()->json(['error' => $e->errors()], 422);
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Work locations with their default rule and assigned-employee count.
     */
    protected function locationsWithMeta()
    {
        return WorkLocation::with(['attendanceType', 'attendanceTypes:id,name,slug', 'biometricDevices:id,name'])->withCount('employees')->get();
    }

    /**
     * Sync the location's multi-method attendance type set (work_location_attendance_type),
     * and keep the legacy single attendance_type_id in sync (first selected) for back-compat.
     */
    protected function syncAttendanceTypes(WorkLocation $location, Request $request): void
    {
        if (! $request->has('attendance_type_ids')) {
            return;
        }
        $ids = collect($request->input('attendance_type_ids', []))
            ->filter(fn ($id) => $id !== null && $id !== '')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        $intervals = $request->input('attendance_type_tracking_intervals', []);
        $syncData = $ids->mapWithKeys(fn (int $id) => [
            $id => ['tracking_interval_minutes' => (int) ($intervals[$id] ?? 30)],
        ])->all();

        $location->attendanceTypes()->sync($syncData);
        // Keep legacy single FK pointing at the first method (or null) for back-compat.
        $location->forceFill(['attendance_type_id' => $ids->first()])->save();

        // Zone model: biometric device subset for this location.
        if ($request->has('biometric_device_ids')) {
            $deviceIds = collect($request->input('biometric_device_ids', []))
                ->filter(fn ($id) => $id !== null && $id !== '')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values();
            $location->biometricDevices()->sync($deviceIds->all());
        }
    }

    /**
     * Validate and normalise the work-location payload for create/update.
     * Accepts the legacy `location` alias for the name field.
     */
    protected function validatePayload(Request $request, ?int $ignoreId = null): array
    {
        // Support both `name` and the legacy `location` field used by the form.
        if ($request->filled('location') && ! $request->filled('name')) {
            $request->merge(['name' => $request->input('location')]);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('work_locations', 'name')->ignore($ignoreId)],
            'code' => ['nullable', 'string', 'max:50', Rule::unique('work_locations', 'code')->ignore($ignoreId)],
            'description' => ['nullable', 'string', 'max:1000'],
            'address' => ['nullable', 'string', 'max:500'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'geofence_radius' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'timezone' => ['nullable', 'string', 'max:64'],
            'is_active' => ['nullable', 'boolean'],
            'attendance_type_id' => ['nullable', 'exists:attendance_types,id'],
            'attendance_type_ids' => ['nullable', 'array'],
            'attendance_type_ids.*' => ['integer', 'exists:attendance_types,id'],
            'attendance_type_tracking_intervals' => ['nullable', 'array'],
            'attendance_type_tracking_intervals.*' => ['required', 'integer', 'min:1', 'max:1440'],
            'biometric_device_ids' => ['nullable', 'array'],
            'biometric_device_ids.*' => ['integer', 'exists:biometric_devices,id'],
        ], [
            'name.required' => 'Work location name is required.',
            'name.unique' => 'A work location with this name already exists.',
            'code.unique' => 'A work location with this code already exists.',
        ]);

        $validated['is_active'] = $request->has('is_active') ? $request->boolean('is_active') : true;

        // Not columns — handled separately via pivots in syncAttendanceTypes().
        unset($validated['attendance_type_ids'], $validated['attendance_type_tracking_intervals'], $validated['biometric_device_ids']);

        return $validated;
    }
}
