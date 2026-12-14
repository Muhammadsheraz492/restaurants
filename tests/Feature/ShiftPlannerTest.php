<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Shift;
use App\Models\ShiftAssignment;
use App\Models\Tenant;
use App\Models\User;
use App\Services\EmployeeOnboardingService;
use App\Services\TenantProvisioningService;
use App\Support\Roles;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ShiftPlannerTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Shift Planner Restaurant',
            'slug' => 'shift-planner-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@shift-planner.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);
        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
    }

    protected function employee(string $first = 'Ayesha'): Employee
    {
        return app(EmployeeOnboardingService::class)->createWithSalary(
            ['first_name' => $first, 'last_name' => 'Khan', 'position' => 'waiter', 'employee_type' => 'full_time', 'joining_date' => '2026-01-01'],
            ['pay_type' => 'monthly', 'salary_type' => 'fixed', 'base_amount' => 30_000_00],
            $this->tenant->id,
            null,
        );
    }

    protected function shift(array $data = []): array
    {
        return $this->actingAs($this->user, 'user')->postJson('/api/v1/hr/shifts', $data + [
            'name' => 'Morning',
            'starts_at' => '09:00',
            'ends_at' => '17:00',
            'break_minutes' => 60,
            'color' => '#10b981',
        ])->assertCreated()->json('data');
    }

    public function test_a_shift_is_created_with_its_working_hours(): void
    {
        $shift = $this->shift();

        $this->assertSame('MOR', $shift['code']);
        $this->assertEquals(7, $shift['paid_hours']);
        $this->assertFalse($shift['crosses_midnight']);
        $this->assertSame('#10b981', $shift['color']);

        $night = $this->shift(['name' => 'Night', 'starts_at' => '22:00', 'ends_at' => '06:00', 'break_minutes' => 30]);
        $this->assertEquals(7.5, $night['paid_hours']);
        $this->assertTrue($night['crosses_midnight']);
    }

    public function test_the_code_is_made_from_the_name_and_kept_unique(): void
    {
        $this->assertSame('MOR', $this->shift()['code']);
        // Names are unique now (HR-010); a different name making the same code
        // still gets the next free one.
        $this->assertSame('MOR2', $this->shift(['name' => 'Mornings'])['code']);
        $this->assertSame('ES', $this->shift(['name' => 'Evening shift'])['code']);

        // A code sent by the client is ignored, and an edit never changes it.
        $late = $this->shift(['name' => 'Late', 'code' => 'HACK']);
        $this->assertSame('LAT', $late['code']);

        $this->actingAs($this->user, 'user')->putJson("/api/v1/hr/shifts/{$late['id']}", [
            'name' => 'Very late', 'starts_at' => '12:00', 'ends_at' => '20:00',
        ])->assertOk()->assertJsonPath('data.code', 'LAT');
    }

    public function test_shift_input_is_validated(): void
    {
        $this->shift();
        $as = $this->actingAs($this->user, 'user');

        $as->postJson('/api/v1/hr/shifts', ['name' => 'Zero', 'starts_at' => '10:00', 'ends_at' => '10:00'])
            ->assertUnprocessable()->assertJsonValidationErrors('ends_at');

        $as->postJson('/api/v1/hr/shifts', ['name' => 'Bad', 'starts_at' => '9am', 'ends_at' => '17:00', 'color' => 'red'])
            ->assertUnprocessable()->assertJsonValidationErrors(['starts_at', 'color']);
    }

    public function test_the_planner_shows_the_week_and_days_can_be_assigned_changed_and_cleared(): void
    {
        $shift = $this->shift();
        $employee = $this->employee();
        $as = $this->actingAs($this->user, 'user');

        // A Wednesday lands in the Monday-to-Sunday week that holds it.
        $week = $as->getJson('/api/v1/hr/roster?week_start=2026-09-23')->assertOk()->json('data');
        $this->assertSame('2026-09-21', $week['week_start']);
        $this->assertCount(7, $week['days']);
        $this->assertSame($employee->id, $week['employees'][0]['id']);

        $as->postJson('/api/v1/hr/roster', ['employee_id' => $employee->id, 'business_date' => '2026-09-22', 'shift_id' => $shift['id']])->assertCreated();
        $as->postJson('/api/v1/hr/roster', ['employee_id' => $employee->id, 'business_date' => '2026-09-23'])->assertCreated();

        $schedule = $as->getJson('/api/v1/hr/roster?week_start=2026-09-21')->json("data.schedule.{$employee->id}");
        $this->assertSame($shift['id'], $schedule['2026-09-22']['shift_id']);
        $this->assertTrue($schedule['2026-09-23']['is_day_off']);

        // Re-assigning replaces the day rather than adding a second row.
        $as->postJson('/api/v1/hr/roster', ['employee_id' => $employee->id, 'business_date' => '2026-09-23', 'shift_id' => $shift['id']])->assertCreated();
        $this->assertSame(1, ShiftAssignment::where('employee_id', $employee->id)->whereDate('business_date', '2026-09-23')->count());

        $as->deleteJson('/api/v1/hr/roster?employee_id='.$employee->id.'&business_date=2026-09-23')->assertOk();
        $this->assertSame(1, ShiftAssignment::where('employee_id', $employee->id)->count());
    }

    public function test_copying_a_week_repeats_it_on_the_target_week(): void
    {
        $shift = $this->shift();
        $a = $this->employee('Ayesha');
        $b = $this->employee('Bilal');
        $as = $this->actingAs($this->user, 'user');

        $as->postJson('/api/v1/hr/roster', ['employee_id' => $a->id, 'business_date' => '2026-09-14', 'shift_id' => $shift['id']]);
        $as->postJson('/api/v1/hr/roster', ['employee_id' => $b->id, 'business_date' => '2026-09-20']);

        $as->postJson('/api/v1/hr/roster/copy-week', ['source_week' => '2026-09-14', 'target_week' => '2026-09-21'])->assertOk();

        $this->assertDatabaseHas('shift_assignments', ['employee_id' => $a->id, 'business_date' => '2026-09-21 00:00:00', 'shift_id' => $shift['id']]);
        $this->assertDatabaseHas('shift_assignments', ['employee_id' => $b->id, 'business_date' => '2026-09-27 00:00:00', 'is_day_off' => true]);

        $as->postJson('/api/v1/hr/roster/copy-week', ['source_week' => '2026-09-21', 'target_week' => '2026-09-23'])
            ->assertStatus(422);
    }

    public function test_deleting_a_shift_hides_it_and_clears_its_upcoming_days_only(): void
    {
        $shift = $this->shift();
        $employee = $this->employee();
        $past = now()->subDays(3)->toDateString();
        $future = now()->addDays(3)->toDateString();

        foreach ([$past, $future] as $date) {
            ShiftAssignment::create(['tenant_id' => $this->tenant->id, 'employee_id' => $employee->id, 'shift_id' => $shift['id'], 'business_date' => $date]);
        }

        $this->actingAs($this->user, 'user')->deleteJson("/api/v1/hr/shifts/{$shift['id']}")->assertOk();

        $this->assertSoftDeleted('shifts', ['id' => $shift['id']]);
        $this->assertSame([$past], ShiftAssignment::pluck('business_date')->map->toDateString()->all());
        $this->assertSame('Morning', ShiftAssignment::first()->shift->name);

        // Gone from the list, and can no longer be rostered.
        $this->actingAs($this->user, 'user')->getJson('/api/v1/hr/shifts')->assertJsonCount(0, 'data');
        $this->actingAs($this->user, 'user')->postJson('/api/v1/hr/roster', ['employee_id' => $employee->id, 'business_date' => $future, 'shift_id' => $shift['id']])
            ->assertUnprocessable();
    }

    public function test_shifts_have_their_own_permissions(): void
    {
        $shift = $this->shift();
        $employee = $this->employee();

        $role = Role::create(['name' => 'Planner', 'guard_name' => Roles::GUARD, 'is_system' => false]);
        $role->syncPermissions(['hr.shifts.view', 'hr.shifts.assign']);
        $this->user->syncRoles([$role]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->user->unsetRelation('roles')->unsetRelation('permissions');

        $as = $this->actingAs($this->user, 'user');
        $as->getJson('/api/v1/hr/roster')->assertOk();
        $as->postJson('/api/v1/hr/roster', ['employee_id' => $employee->id, 'business_date' => '2026-09-22', 'shift_id' => $shift['id']])->assertCreated();
        $as->postJson('/api/v1/hr/shifts', ['name' => 'X', 'starts_at' => '10:00', 'ends_at' => '12:00'])->assertForbidden();
        $as->deleteJson("/api/v1/hr/shifts/{$shift['id']}")->assertForbidden();
        $as->getJson('/api/v1/hr/attendance')->assertForbidden();
    }
}
