<?php

namespace Tests\Feature\Settings;

use App\Models\HRM\AttendanceType;
use App\Models\User;
use App\Models\WorkLocation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class WorkLocationTrackingSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_save_a_location_interval_per_attendance_type(): void
    {
        Permission::findOrCreate('attendance.settings', 'web');
        Permission::findOrCreate('employees.view', 'web');
        $admin = User::factory()->create();
        $admin->givePermissionTo('attendance.settings');
        $admin->givePermissionTo('employees.view');
        $attendanceType = AttendanceType::factory()->create();

        $this->actingAs($admin)->postJson('/work-locations/add', [
            'location' => 'Interval Site',
            'attendance_type_ids' => [$attendanceType->id],
            'attendance_type_tracking_intervals' => [
                (string) $attendanceType->id => 17,
            ],
        ])
            ->assertCreated();

        $workLocation = WorkLocation::query()->where('name', 'Interval Site')->firstOrFail();

        $this->assertDatabaseHas('work_location_attendance_type', [
            'attendance_type_id' => $attendanceType->id,
            'tracking_interval_minutes' => 17,
        ]);

        $this->getJson("/work-locations/{$workLocation->id}")
            ->assertOk()
            ->assertJsonPath('work_location.attendance_types.0.pivot.tracking_interval_minutes', 17);
    }

    public function test_admin_gets_the_default_tracking_interval_in_location_pivot_metadata(): void
    {
        Permission::findOrCreate('attendance.settings', 'web');
        Permission::findOrCreate('employees.view', 'web');
        $admin = User::factory()->create();
        $admin->givePermissionTo(['attendance.settings', 'employees.view']);
        $attendanceType = AttendanceType::factory()->create();

        $this->actingAs($admin)->postJson('/work-locations/add', [
            'location' => 'Default Interval Site',
            'attendance_type_ids' => [$attendanceType->id],
        ])->assertCreated();

        $workLocation = WorkLocation::query()->where('name', 'Default Interval Site')->firstOrFail();

        $this->assertDatabaseHas('work_location_attendance_type', [
            'work_location_id' => $workLocation->id,
            'attendance_type_id' => $attendanceType->id,
            'tracking_interval_minutes' => 30,
        ]);

        $this->getJson("/work-locations/{$workLocation->id}")
            ->assertOk()
            ->assertJsonPath('work_location.attendance_types.0.pivot.tracking_interval_minutes', 30);
    }

    public function test_admin_cannot_save_an_invalid_location_tracking_interval(): void
    {
        Permission::findOrCreate('attendance.settings', 'web');
        $admin = User::factory()->create();
        $admin->givePermissionTo('attendance.settings');
        $attendanceType = AttendanceType::factory()->create();

        $this->actingAs($admin)->postJson('/work-locations/add', [
            'location' => 'Invalid Interval Site',
            'attendance_type_ids' => [$attendanceType->id],
            'attendance_type_tracking_intervals' => [
                (string) $attendanceType->id => 0,
            ],
        ])->assertUnprocessable();

        $this->assertDatabaseMissing('work_locations', ['name' => 'Invalid Interval Site']);
    }
}
