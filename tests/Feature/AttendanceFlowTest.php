<?php

namespace Tests\Feature;

use App\Models\Attendance;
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

class AttendanceFlowTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected User $user;
    protected Shift $day;
    protected Shift $night;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Attendance Restaurant',
            'slug' => 'attendance-flow-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@attendance-flow.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);
        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();

        // 09:00–17:00 with an hour's break: 7 paid hours.
        $this->day = Shift::create(['tenant_id' => $this->tenant->id, 'name' => 'Day', 'code' => 'DAY', 'starts_at' => '09:00', 'ends_at' => '17:00', 'break_minutes' => 60, 'is_active' => true]);
        // 22:00–06:00 with half an hour's break: 7.5 paid hours, overnight.
        $this->night = Shift::create(['tenant_id' => $this->tenant->id, 'name' => 'Night', 'code' => 'NIG', 'starts_at' => '22:00', 'ends_at' => '06:00', 'break_minutes' => 30, 'is_active' => true]);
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

    protected function roster(Employee $e, string $date, ?Shift $shift): void
    {
        ShiftAssignment::create([
            'tenant_id' => $this->tenant->id, 'employee_id' => $e->id, 'business_date' => $date,
            'shift_id' => $shift?->id, 'is_day_off' => $shift === null,
        ]);
    }

    /** Add one attendance day through the bulk endpoint and return what was stored. */
    protected function day(Employee $e, string $date, string $in, ?string $out): Attendance
    {
        $this->actingAs($this->user, 'user')->postJson('/api/v1/hr/attendance/bulk', [
            'type' => 'attendance', 'mode' => 'single', 'date' => $date,
            'clock_in_time' => $in, 'clock_out_time' => $out, 'employee_ids' => [$e->id],
        ])->assertCreated();

        return Attendance::where('employee_id', $e->id)->whereDate('business_date', $date)->sole();
    }

    public function test_a_day_is_measured_against_the_rostered_shift(): void
    {
        $e = $this->employee();
        foreach (['2026-09-01', '2026-09-02', '2026-09-03', '2026-09-04', '2026-09-05'] as $d) {
            $this->roster($e, $d, $this->day);
        }

        // Ten minutes late is inside the grace: a full, on-time day.
        $a = $this->day($e, '2026-09-01', '09:10', '17:00');
        $this->assertSame(['present', 0, 410, 0], [$a->status, $a->late_minutes, $a->work_minutes, $a->overtime_minutes]);
        $this->assertEquals(6.83, (float) $a->hours_worked);
        $this->assertSame($this->day->id, $a->shift_id);

        // In at 09:40: late counts from 09:15 (start + 15 grace), so 25 minutes.
        $a = $this->day($e, '2026-09-02', '09:40', '17:00');
        $this->assertSame(['late', 25], [$a->status, $a->late_minutes]);

        // Out at 18:30: overtime counts from 17:30 (end + 30), so 60 — and it
        // first pays back the 25 late, leaving 35.
        $a = $this->day($e, '2026-09-03', '09:40', '18:30');
        $this->assertSame(['present', 0, 35], [$a->status, $a->late_minutes, $a->overtime_minutes]);
        $this->assertEquals(0.58, (float) $a->overtime_hours);

        // Under half the shift: a half day; early leave counts from 16:45.
        $a = $this->day($e, '2026-09-04', '09:00', '11:00');
        $this->assertSame(['half_day', 60, 345], [$a->status, $a->work_minutes, $a->early_leave_minutes]);
        $this->assertSame(0.5, $a->payableDays());

        // No clock-out yet.
        $a = $this->day($e, '2026-09-05', '09:00', null);
        $this->assertSame('incomplete', $a->status);
    }

    public function test_an_overnight_shift_ends_the_next_morning(): void
    {
        $e = $this->employee();
        $this->roster($e, '2026-09-10', $this->night);

        $a = $this->day($e, '2026-09-10', '22:00', '07:00');

        $this->assertSame('2026-09-11 07:00:00', $a->clock_out->toDateTimeString());
        // Ends 06:00; overtime from 06:30.
        $this->assertSame(['present', 510, 30], [$a->status, $a->work_minutes, $a->overtime_minutes]);
    }

    public function test_a_clock_out_before_the_clock_in_is_refused_when_it_would_be_a_marathon(): void
    {
        $e = $this->employee();
        $as = $this->actingAs($this->user, 'user');

        // 10:00 in, 08:00 out is a slip, not a 22-hour shift.
        $as->postJson('/api/v1/hr/attendance/bulk', [
            'type' => 'attendance', 'mode' => 'single', 'date' => '2026-09-23',
            'clock_in_time' => '10:00', 'clock_out_time' => '08:00', 'employee_ids' => [$e->id],
        ])->assertStatus(422)->assertJsonValidationErrors('clock_out_time');
        $this->assertSame(0, Attendance::count());

        // The same through clock-in then clock-out.
        $as->postJson('/api/v1/hr/attendance/clock-in', ['date' => '2026-09-23', 'time' => '10:00', 'employee_ids' => [$e->id]])->assertOk();
        $as->postJson('/api/v1/hr/attendance/clock-out', ['date' => '2026-09-23', 'time' => '08:00', 'employee_ids' => [$e->id]])
            ->assertStatus(422)->assertJsonValidationErrors('time');
        $this->assertNull(Attendance::sole()->clock_out);

        // A real night shift still rolls into the next morning.
        $as->postJson('/api/v1/hr/attendance/clock-out', ['date' => '2026-09-23', 'time' => '02:00', 'employee_ids' => [$e->id]])->assertOk();
        $this->assertSame('2026-09-24 02:00:00', Attendance::sole()->clock_out->toDateTimeString());
    }

    public function test_nobody_can_be_marked_present_on_a_day_that_has_not_come(): void
    {
        $e = $this->employee();
        $as = $this->actingAs($this->user, 'user');
        $future = now()->addYear()->toDateString();

        $as->postJson('/api/v1/hr/attendance/clock-in', ['date' => $future, 'time' => '09:00', 'employee_ids' => [$e->id]])
            ->assertStatus(422)->assertJsonValidationErrors('date');
        $as->postJson('/api/v1/hr/attendance/bulk', [
            'type' => 'attendance', 'mode' => 'single', 'date' => $future,
            'clock_in_time' => '09:00', 'employee_ids' => [$e->id],
        ])->assertStatus(422)->assertJsonValidationErrors('date');

        // Leave, though, is planned ahead.
        $as->postJson('/api/v1/hr/attendance/bulk', [
            'type' => 'leave', 'mode' => 'single', 'date' => $future, 'employee_ids' => [$e->id],
        ])->assertCreated();
    }

    public function test_a_rostered_day_off_and_no_shift(): void
    {
        $off = $this->employee('Bilal');
        $this->roster($off, '2026-09-12', null);

        // Working a day off: present, and every minute is overtime.
        $a = $this->day($off, '2026-09-12', '10:00', '14:00');
        $this->assertSame(['present', 240, 240], [$a->status, $a->work_minutes, $a->overtime_minutes]);

        // Nobody rostered: measured against the business hours (09:00–17:00, 8h).
        // In at 11:30 is 135 late (from 09:15), and 3½ hours is under half the day.
        $free = $this->employee('Sana');
        $a = $this->day($free, '2026-09-12', '11:30', '15:00');
        $this->assertSame(['half_day', 210, 135, 0, null], [$a->status, $a->work_minutes, $a->late_minutes, $a->overtime_minutes, $a->shift_id]);

        // A full business day on time is present.
        $a = $this->day($free, '2026-09-13', '09:00', '17:00');
        $this->assertSame(['present', 480, 0], [$a->status, $a->work_minutes, $a->late_minutes]);
    }

    public function test_early_check_in_counts_as_overtime_when_allowed(): void
    {
        $e = $this->employee();
        foreach (['2026-09-17', '2026-09-18'] as $d) {
            $this->roster($e, $d, $this->day);
        }

        // An hour before a 09:00 shift is work; overtime counts from 08:30, so 30.
        $a = $this->day($e, '2026-09-17', '08:00', '17:00');
        $this->assertSame(['present', 480, 30], [$a->status, $a->work_minutes, $a->overtime_minutes]);

        // Early check-in off: a check-in before 09:00 is refused, wherever it comes from.
        $as = $this->actingAs($this->user, 'user');
        $as->putJson('/api/v1/hr/attendance/settings', $this->settings(['allow_early_checkin' => false]))->assertOk();

        $as->postJson('/api/v1/hr/attendance/bulk', [
            'type' => 'attendance', 'mode' => 'single', 'date' => '2026-09-18',
            'clock_in_time' => '08:00', 'clock_out_time' => '17:00', 'employee_ids' => [$e->id],
        ])->assertUnprocessable()->assertJsonValidationErrors('clock_in_time');

        $as->postJson('/api/v1/hr/attendance/clock-in', ['date' => '2026-09-18', 'time' => '08:30', 'employee_ids' => [$e->id]])
            ->assertUnprocessable()->assertJsonValidationErrors('time');
        $this->assertSame(0, Attendance::whereDate('business_date', '2026-09-18')->count());

        // On time is fine.
        $as->postJson('/api/v1/hr/attendance/clock-in', ['date' => '2026-09-18', 'time' => '09:00', 'employee_ids' => [$e->id]])->assertOk();
    }

    public function test_early_check_out_and_overtime_follow_the_settings(): void
    {
        $e = $this->employee();
        $this->roster($e, '2026-09-19', $this->day);
        $as = $this->actingAs($this->user, 'user');

        $as->putJson('/api/v1/hr/attendance/settings', $this->settings(['allow_early_checkout' => false, 'calculate_overtime' => false]))->assertOk();

        // Leaving at 16:00 on a shift that ends at 17:00 is refused.
        $as->postJson('/api/v1/hr/attendance/bulk', [
            'type' => 'attendance', 'mode' => 'single', 'date' => '2026-09-19',
            'clock_in_time' => '09:00', 'clock_out_time' => '16:00', 'employee_ids' => [$e->id],
        ])->assertUnprocessable()->assertJsonValidationErrors('clock_out_time');

        // Staying two hours over records no overtime while it is switched off.
        $a = $this->day($e, '2026-09-19', '09:00', '19:00');
        $this->assertSame(0, $a->overtime_minutes);
    }

    public function test_business_hours_come_from_the_settings_but_a_shift_wins(): void
    {
        $withShift = $this->employee('Ayesha');
        $without = $this->employee('Bilal');
        $this->roster($withShift, '2026-09-24', $this->day);

        $this->actingAs($this->user, 'user')->putJson('/api/v1/hr/attendance/settings', $this->settings([
            'business_start_time' => '12:00', 'business_end_time' => '20:00', 'working_hours' => 8,
        ]))->assertOk()->assertJsonPath('data.business_start_time', '12:00');

        // No shift: 12:00 is on time.
        $this->assertSame(['present', 0], [($a = $this->day($without, '2026-09-24', '12:00', '20:00'))->status, $a->late_minutes]);
        // On the 09:00 shift, the business hours do not apply: late from 09:15.
        $this->assertSame(['late', 165], [($a = $this->day($withShift, '2026-09-24', '12:00', '17:00'))->status, $a->late_minutes]);
    }

    public function test_grace_and_overtime_minutes_come_from_the_settings(): void
    {
        $e = $this->employee();
        foreach (['2026-09-15', '2026-09-16'] as $d) {
            $this->roster($e, $d, $this->day);
        }

        // Ten minutes grace, overtime from ten minutes after the end.
        $this->actingAs($this->user, 'user')->putJson('/api/v1/hr/attendance/settings', $this->settings([
            'grace_minutes' => 10, 'overtime_after_minutes' => 10,
        ]))->assertOk()->assertJsonPath('data.grace_minutes', 10);

        // 09:30 is 20 late (from 09:10); out at 17:05 is inside the ten minutes.
        $a = $this->day($e, '2026-09-15', '09:30', '17:05');
        $this->assertSame(['late', 20, 0], [$a->status, $a->late_minutes, $a->overtime_minutes]);

        // On time, out at 18:00: 50 overtime (from 17:10).
        $a = $this->day($e, '2026-09-16', '09:00', '18:00');
        $this->assertSame(['present', 0, 50], [$a->status, $a->late_minutes, $a->overtime_minutes]);
    }

    public function test_a_rostered_day_off_is_marked_in_attendance_automatically(): void
    {
        $e = $this->employee();
        $as = $this->actingAs($this->user, 'user');
        $shift = $this->day;

        // Planned as a day off in the planner: attendance follows at once.
        $as->postJson('/api/v1/hr/roster', ['employee_id' => $e->id, 'business_date' => '2026-09-27'])->assertCreated();
        $this->assertSame('day_off', Attendance::where('employee_id', $e->id)->whereDate('business_date', '2026-09-27')->sole()->status);

        // Changed back to a shift: the automatic day off goes.
        $as->postJson('/api/v1/hr/roster', ['employee_id' => $e->id, 'business_date' => '2026-09-27', 'shift_id' => $shift->id])->assertCreated();
        $this->assertSame(0, Attendance::where('employee_id', $e->id)->count());

        // A day off already in the roster shows up when attendance is looked at.
        $this->roster($e, '2026-09-28', null);
        $as->getJson('/api/v1/hr/attendance?date=2026-09-28')->assertOk()
            ->assertJsonPath('data.0.status', 'day_off')
            ->assertJsonPath('data.0.schedule.source', 'off')
            ->assertJsonPath('meta.summary.day_off', 1);
    }

    public function test_saving_settings_leaves_attendance_already_marked_alone(): void
    {
        $e = $this->employee();
        $date = now()->startOfMonth()->toDateString();
        $a = $this->day($e, $date, '09:00', '18:00');
        $this->assertSame(['present', 30], [$a->status, $a->overtime_minutes]);

        // Switching overtime off, and moving the business day, changes nothing
        // about the day already recorded.
        $this->actingAs($this->user, 'user')->putJson('/api/v1/hr/attendance/settings', $this->settings([
            'business_start_time' => '10:00', 'business_end_time' => '17:00', 'working_hours' => 7, 'calculate_overtime' => false,
        ]))->assertOk();

        $this->assertSame(['present', 30, 0, 540], [
            $a->fresh()->status, $a->fresh()->overtime_minutes, $a->fresh()->late_minutes, $a->fresh()->work_minutes,
        ]);

        // A day marked after the change follows the new settings: in at 11:00
        // is 45 late against the new 10:00 start, and overtime is off.
        $b = $this->day($e, now()->startOfMonth()->addDay()->toDateString(), '11:00', '18:00');
        $this->assertSame(['late', 45, 0], [$b->status, $b->late_minutes, $b->overtime_minutes]);
    }

    protected function settings(array $overrides = []): array
    {
        return $overrides + [
            'business_start_time' => '09:00',
            'business_end_time' => '17:00',
            'working_hours' => 8,
            'grace_minutes' => 15,
            'overtime_after_minutes' => 30,
            'allow_early_checkin' => true,
            'allow_early_checkout' => true,
            'calculate_overtime' => true,
        ];
    }

    public function test_bulk_leave_and_day_off_over_a_range_skip_existing_days(): void
    {
        $e = $this->employee();
        $this->day($e, '2026-09-15', '09:00', '17:00');
        $as = $this->actingAs($this->user, 'user');

        $as->postJson('/api/v1/hr/attendance/bulk', [
            'type' => 'leave', 'mode' => 'range', 'start_date' => '2026-09-14', 'end_date' => '2026-09-17', 'employee_ids' => [$e->id],
        ])->assertCreated()->assertJsonPath('data.created', 3);

        // The 15th already had a present day; only the other three became leave.
        $this->assertSame(
            ['2026-09-14' => 'leave', '2026-09-15' => 'present', '2026-09-16' => 'leave', '2026-09-17' => 'leave'],
            Attendance::where('employee_id', $e->id)->whereBetween('business_date', ['2026-09-14', '2026-09-17'])->orderBy('business_date')->get()
                ->mapWithKeys(fn ($a) => [$a->business_date->toDateString() => $a->status])->all(),
        );

        $as->postJson('/api/v1/hr/attendance/bulk', [
            'type' => 'day_off', 'mode' => 'single', 'date' => '2026-09-18', 'employee_ids' => [$e->id],
        ])->assertCreated();
        $off = Attendance::where('employee_id', $e->id)->whereDate('business_date', '2026-09-18')->sole();
        $this->assertSame(['day_off', 0, 1.0], [$off->status, $off->work_minutes, $off->payableDays()]);

        // Everything already recorded: nothing to add.
        $as->postJson('/api/v1/hr/attendance/bulk', [
            'type' => 'leave', 'mode' => 'single', 'date' => '2026-09-18', 'employee_ids' => [$e->id],
        ])->assertStatus(422);
    }

    public function test_manual_clock_in_and_out_for_several_people(): void
    {
        $a = $this->employee('Ayesha');
        $b = $this->employee('Bilal');
        $this->roster($a, '2026-09-20', $this->day);
        $as = $this->actingAs($this->user, 'user');

        $as->postJson('/api/v1/hr/attendance/clock-in', ['date' => '2026-09-20', 'time' => '09:00', 'employee_ids' => [$a->id, $b->id]])->assertOk();
        $this->assertSame(2, Attendance::where('status', 'incomplete')->count());

        // Clocking in again skips them.
        $as->postJson('/api/v1/hr/attendance/clock-in', ['date' => '2026-09-20', 'time' => '09:30', 'employee_ids' => [$a->id]])->assertStatus(422);

        $as->postJson('/api/v1/hr/attendance/clock-out', ['date' => '2026-09-20', 'time' => '17:00', 'employee_ids' => [$a->id]])
            ->assertOk()->assertJsonPath('data.done.0', 'Ayesha Khan');
        $this->assertSame('present', Attendance::where('employee_id', $a->id)->sole()->status);

        // A second clock-out finds nothing open.
        $as->postJson('/api/v1/hr/attendance/clock-out', ['date' => '2026-09-20', 'time' => '18:00', 'employee_ids' => [$a->id]])->assertStatus(422);

        $day = $as->getJson('/api/v1/hr/attendance?date=2026-09-20')->assertOk();
        $day->assertJsonPath('meta.summary.present', 1)->assertJsonPath('meta.summary.incomplete', 1)->assertJsonCount(2, 'data');
    }

    public function test_a_record_can_be_corrected(): void
    {
        $e = $this->employee();
        $this->roster($e, '2026-09-22', $this->day);
        $a = $this->day($e, '2026-09-22', '09:00', null);
        $as = $this->actingAs($this->user, 'user');

        // Automatic: the times decide.
        $as->putJson("/api/v1/hr/attendance/{$a->id}", ['business_date' => '2026-09-22', 'status' => 'auto', 'clock_in_time' => '09:45', 'clock_out_time' => '17:00'])
            ->assertOk()->assertJsonPath('data.status', 'late')->assertJsonPath('data.late_minutes', 30)->assertJsonPath('data.edited_by', 'Admin');

        // A chosen status sticks.
        $as->putJson("/api/v1/hr/attendance/{$a->id}", ['business_date' => '2026-09-22', 'status' => 'leave'])
            ->assertOk()->assertJsonPath('data.status', 'leave')->assertJsonPath('data.work_minutes', 0);
    }

    public function test_the_report_totals_each_employee(): void
    {
        $e = $this->employee();
        foreach (['2026-08-03', '2026-08-04'] as $d) {
            $this->roster($e, $d, $this->day);
        }
        $this->day($e, '2026-08-03', '09:00', '17:00');
        $this->day($e, '2026-08-04', '09:40', '17:00');

        $res = $this->actingAs($this->user, 'user')->getJson('/api/v1/hr/attendance/report?from=2026-08-03&to=2026-08-04')->assertOk();

        $res->assertJsonPath('data.0.present', 1)
            ->assertJsonPath('data.0.late', 1)
            ->assertJsonPath('data.0.late_minutes', 25)
            ->assertJsonPath('data.0.rate', 100)
            ->assertJsonPath('meta.days', 2);

        $this->actingAs($this->user, 'user')->getJson("/api/v1/hr/attendance/employee/{$e->id}?from=2026-08-01&to=2026-08-31")
            ->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.summary.work_minutes', 800);
    }

    public function test_viewing_attendance_does_not_allow_marking_it(): void
    {
        $e = $this->employee();
        $role = Role::create(['name' => 'Viewer', 'guard_name' => Roles::GUARD, 'is_system' => false]);
        $role->syncPermissions(['hr.attendance.view']);
        $this->user->syncRoles([$role]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->user->unsetRelation('roles')->unsetRelation('permissions');

        $as = $this->actingAs($this->user, 'user');
        $as->getJson('/api/v1/hr/attendance')->assertOk();
        $as->getJson('/api/v1/hr/attendance/report')->assertOk();
        $as->postJson('/api/v1/hr/attendance/clock-in', ['date' => '2026-09-20', 'time' => '09:00', 'employee_ids' => [$e->id]])->assertForbidden();
    }
}
