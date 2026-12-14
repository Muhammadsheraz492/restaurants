<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Employee;
use App\Models\Tenant;
use App\Models\User;
use App\Services\EmployeeOnboardingService;
use App\Services\PayrollService;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * HR-001 as QA found it: a monthly employee with 1.5 days of attendance in
 * September, nothing else marked. The payslip says "Days paid 1.5 / 26".
 */
class PayrollAttendanceTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Payroll Attendance Restaurant',
            'slug' => 'payroll-attendance-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@payroll-attendance.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);
        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
    }

    protected function attendance(Employee $e, string $date, string $status, float $hours): void
    {
        Attendance::create([
            'tenant_id' => $this->tenant->id,
            'employee_id' => $e->id,
            'business_date' => $date,
            'status' => $status,
            'hours_worked' => $hours,
            'overtime_hours' => 0,
        ]);
    }

    public function test_base_pay_matches_the_days_the_payslip_says_were_paid(): void
    {
        // QA-Bilal Cashier: Rs 45,000 a month, joined 1 September.
        $bilal = app(EmployeeOnboardingService::class)->createWithSalary(
            ['first_name' => 'Bilal', 'last_name' => 'Cashier', 'position' => 'cashier', 'employee_type' => 'full_time', 'joining_date' => '2026-09-01'],
            ['pay_type' => 'monthly', 'salary_type' => 'fixed', 'base_amount' => 45_000_00],
            $this->tenant->id,
            null,
        );

        $this->attendance($bilal, '2026-09-28', Attendance::STATUS_HALF_DAY, 2);
        $this->attendance($bilal, '2026-09-29', Attendance::STATUS_PRESENT, 8.58);

        $line = app(PayrollService::class)->create([
            'period_start' => '2026-09-01',
            'period_end' => '2026-09-30',
            'created_by' => $this->user->id,
        ])->lines()->sole();

        $this->assertSame(1.5, (float) $line->days_worked);
        $this->assertSame(1_730_77, (int) $line->base_rate);

        // 1.5 days x Rs 1,730.77 = Rs 2,596.15 — what "Days paid 1.5 / 26" says.
        // Exact: 45,000 x 1.5 / 26, rounded once (HR-014) - not 1.5 x the rounded day rate (2,596.16).
        $this->assertSame(2_596_15, (int) $line->base_pay);
    }
}
