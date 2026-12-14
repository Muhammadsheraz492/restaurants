<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Advance;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\EmployeeSalaryComponent;
use App\Models\JournalEntry;
use App\Models\SalaryComponent;
use App\Models\Tenant;
use App\Models\User;
use App\Services\EmployeeOnboardingService;
use App\Services\AdvanceService;
use App\Services\LedgerService;
use App\Services\PayrollService;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Staff & payroll issues as QA found them (HR-002, HR-004 and HR-013 are
 * screen-only).
 */
class StaffPayrollQaFixesTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Staff Restaurant',
            'slug' => 'staff-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@staff.test',
            'admin_password' => 'password',
        ]);
        app(TenantContext::class)->set($this->tenant->id);
        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
    }

    protected function api(string $method, string $uri, array $data = [])
    {
        return $this->actingAs($this->user, 'user')->json($method, "/api/v1/hr/{$uri}", $data);
    }

    protected function employee(string $name = 'Ali', string $joined = '2026-09-28', int $monthly = 30_000_00): Employee
    {
        return app(EmployeeOnboardingService::class)->createWithSalary(
            ['first_name' => $name, 'last_name' => 'Waiter', 'position' => 'waiter', 'employee_type' => 'full_time', 'joining_date' => $joined],
            ['pay_type' => 'monthly', 'salary_type' => 'fixed', 'base_amount' => $monthly],
            $this->tenant->id,
            null,
        );
    }

    protected function present(Employee $e, string $date, float $hours = 8, int $overtimeMinutes = 0): void
    {
        Attendance::create([
            'tenant_id' => $this->tenant->id, 'employee_id' => $e->id, 'business_date' => $date,
            'status' => Attendance::STATUS_PRESENT, 'hours_worked' => $hours,
            'overtime_hours' => round($overtimeMinutes / 60, 2), 'overtime_minutes' => $overtimeMinutes,
        ]);
    }

    protected function runSeptember()
    {
        return app(PayrollService::class)->create([
            'period_start' => '2026-09-01', 'period_end' => '2026-09-30', 'created_by' => $this->user->id,
        ]);
    }

    /* ---- HR-003 ---------------------------------------------------------- */

    public function test_no_attendance_before_the_joining_date(): void
    {
        $ali = $this->employee();

        $this->api('POST', 'attendance/bulk', [
            'employee_ids' => [$ali->id], 'type' => 'attendance', 'mode' => 'single',
            'date' => '2026-09-20', 'clock_in_time' => '09:00', 'clock_out_time' => '17:00',
        ])->assertStatus(422);
        $this->assertSame(0, Attendance::where('employee_id', $ali->id)->count());

        // A record from before the fix is not paid for.
        $this->present($ali, '2026-09-20');
        $this->present($ali, '2026-09-29');
        $line = $this->runSeptember()->lines()->sole();
        $this->assertSame(1.0, (float) $line->days_worked);
    }

    /* ---- HR-016 ---------------------------------------------------------- */

    public function test_the_joining_date_cannot_move_past_recorded_attendance(): void
    {
        // Run 2: QA2-Joiner joined 1 Sept, with attendance on 25, 28 and 29 Sept.
        $joiner = $this->employee('QA2-Joiner', '2026-09-01');
        foreach (['2026-09-25', '2026-09-28', '2026-09-29'] as $d) {
            $this->present($joiner, $d);
        }

        $edit = fn (string $joined) => $this->api('PUT', "employees/{$joiner->id}", [
            'first_name' => 'QA2-Joiner', 'last_name' => 'Waiter', 'position' => 'waiter', 'employee_type' => 'full_time',
            'joining_date' => $joined,
            'salary_structure' => ['pay_type' => 'monthly', 'salary_type' => 'fixed', 'base_amount' => 30_000_00],
        ]);

        $edit('2026-09-28')
            ->assertStatus(422)->assertJsonValidationErrors(['joining_date' => 'Attendance is recorded on 25 Sep 2026, before this date. Move or remove that attendance first.']);
        $this->assertSame('2026-09-01', $joiner->fresh()->joining_date->toDateString());

        // On or before the first record is fine.
        $edit('2026-09-25')->assertOk();
    }

    public function test_an_employee_with_legacy_pre_joining_attendance_can_still_be_edited(): void
    {
        // HR-017: QA-Ali joined 28 Sept with a 20 Sept record from before the
        // HR-003 rule. Editing anything else must not trip the joining-date rule.
        $ali = $this->employee('QA-Ali', '2026-09-28');
        $this->present($ali, '2026-09-20');
        $this->present($ali, '2026-09-29');

        $edit = fn (string $joined, array $extra = []) => $this->api('PUT', "employees/{$ali->id}", [
            'first_name' => 'QA-Ali', 'last_name' => 'Waiter', 'position' => 'waiter', 'employee_type' => 'full_time',
            'joining_date' => $joined,
            'salary_structure' => ['pay_type' => 'monthly', 'salary_type' => 'fixed', 'base_amount' => 30_000_00],
        ] + $extra);

        // Joining date untouched, another field changed: saves.
        $edit('2026-09-28', ['city' => 'QA3-City'])->assertOk();
        $this->assertSame('QA3-City', $ali->fresh()->city);

        // Moving it earlier never makes things worse: saves.
        $edit('2026-09-25')->assertOk();

        // Moving it past attendance that was AFTER joining is still refused.
        $edit('2026-09-30')
            ->assertStatus(422)->assertJsonValidationErrors(['joining_date' => 'Attendance is recorded on 29 Sep 2026, before this date. Move or remove that attendance first.']);
    }

    public function test_the_attendance_report_leaves_out_days_before_joining(): void
    {
        // A record from before the HR-003 fix: QA-Ali (joined 28 Sept) on 20 Sept.
        $ali = $this->employee();
        $this->present($ali, '2026-09-20');
        $this->present($ali, '2026-09-29');

        $row = collect($this->api('GET', 'attendance/report?from=2026-09-01&to=2026-09-30')->assertOk()->json('data'))
            ->firstWhere('id', $ali->id);

        // The same day payroll pays: one.
        $this->assertSame(1, $row['records']);
        $this->assertSame(1.0, (float) $this->runSeptember()->lines()->sole()->days_worked);
    }

    public function test_the_attendance_report_lists_every_employee(): void
    {
        // Run 3: "All employees" listed only one person for any period.
        $ali = $this->employee('Ali', '2026-09-01');
        $bilal = $this->employee('Bilal', '2026-09-01');
        $hira = $this->employee('Hira', '2026-09-01');
        $this->present($ali, '2026-09-10');
        $this->present($bilal, '2026-09-11');
        $this->present($hira, '2026-09-12');

        $branch = Branch::where('tenant_id', $this->tenant->id)->firstOrFail();

        foreach (['', "&branch_id={$branch->id}"] as $scope) {
            $body = $this->api('GET', "attendance/report?from=2026-09-01&to=2026-09-30{$scope}")->assertOk()->json();
            $ids = collect($body['data'])->pluck('id');

            foreach ([$ali, $bilal, $hira] as $e) {
                $this->assertContains($e->id, $ids, "{$e->name} is missing from the report ({$scope}).");
            }
            $this->assertSame(3, (int) $body['meta']['summary']['records'], "Summary records ({$scope}).");
        }
    }

    /* ---- HR-005 ---------------------------------------------------------- */

    public function test_a_break_must_be_shorter_than_the_shift(): void
    {
        $this->api('POST', 'shifts', ['name' => 'QA-BadBreak', 'starts_at' => '09:00', 'ends_at' => '10:00', 'break_minutes' => 120])
            ->assertStatus(422)->assertJsonValidationErrors('break_minutes');
        // An overnight shift measures across midnight.
        $this->api('POST', 'shifts', ['name' => 'QA-Night', 'starts_at' => '22:00', 'ends_at' => '06:00', 'break_minutes' => 60])
            ->assertCreated();
    }

    /* ---- HR-006 ---------------------------------------------------------- */

    public function test_net_paid_out_counts_only_paid_runs(): void
    {
        $ali = $this->employee('Ali', '2026-09-01');
        $this->present($ali, '2026-09-29');
        $run = $this->runSeptember();
        app(PayrollService::class)->approve($run, $this->user->id);
        $net = (int) $run->fresh()->net_total;
        $this->assertGreaterThan(0, $net);

        $kpis = $this->api('GET', 'payroll')->assertOk()->json('meta.totals');
        $this->assertSame(0, $kpis['net_total']);
        $this->assertSame($net, $kpis['unpaid_total']);
    }

    /* ---- HR-007 ---------------------------------------------------------- */

    public function test_a_joiners_payslip_uses_one_basis(): void
    {
        $ali = $this->employee();
        foreach (['2026-09-28', '2026-09-29', '2026-09-30'] as $d) {
            $this->present($ali, $d);
        }
        $line = $this->runSeptember()->lines()->sole();

        // Days paid 3 / 26 at the day rate on the payslip - not 3 of 30 calendar days.
        $this->assertSame(3.0, (float) $line->days_worked);
        $this->assertSame(26, (int) $line->working_days);
        $this->assertSame((int) round(30_000_00 / 26), (int) $line->base_rate);
        // 30,000 x 3 / 26 = Rs 3,461.54, rounded once (HR-014).
        $this->assertSame((int) round(30_000_00 * 3 / 26), (int) $line->base_pay);
    }

    /* ---- HR-015 ---------------------------------------------------------- */

    public function test_the_run_says_whether_approving_writes_the_journal(): void
    {
        $ali = $this->employee();
        $this->present($ali, '2026-09-29');
        $run = $this->runSeptember();

        // Default setting: approving books nothing - Mark paid does.
        $this->api('GET', "payroll/{$run->id}")->assertOk()->assertJsonPath('data.posts_on_approval', false);
        $before = \App\Models\JournalEntry::count();
        $this->api('POST', "payroll/{$run->id}/approve")->assertOk();
        $this->assertSame($before, \App\Models\JournalEntry::count());

        \App\Models\PayrollSetting::forTenant($this->user->tenant_id, $run->branch_id)->update(['post_on_approval' => true]);
        $this->api('GET', "payroll/{$run->id}")->assertJsonPath('data.posts_on_approval', true);
    }

    /* ---- HR-014 ---------------------------------------------------------- */

    public function test_base_pay_is_rounded_once_not_through_the_day_rate(): void
    {
        // Run 2: QA2-Joiner Waiter, Rs 30,000 a month, present 28 and 29 Sept.
        $ali = $this->employee();
        $this->present($ali, '2026-09-28');
        $this->present($ali, '2026-09-29');
        $line = $this->runSeptember()->lines()->sole();

        // 2 x 30,000 / 26 = Rs 2,307.69 - not 2 x Rs 1,153.85 = Rs 2,307.70.
        $this->assertSame(2_307_69, (int) $line->base_pay);
        $this->assertSame(1_153_85, (int) $line->base_rate, 'the payslip still shows the day rate');
    }

    /* ---- HR-008 ---------------------------------------------------------- */

    public function test_overtime_is_paid_on_exact_minutes(): void
    {
        $ali = $this->employee();
        $this->present($ali, '2026-09-29', 8, 25);
        $line = $this->runSeptember()->lines()->sole();

        $expected = (int) round(25 / 60 * (int) $line->hourly_rate * (float) $line->overtime_multiplier);
        $this->assertSame($expected, (int) $line->overtime_pay);
    }

    /* ---- HR-009 ---------------------------------------------------------- */

    public function test_an_advance_is_paid_from_a_chosen_account_and_cash_is_checked(): void
    {
        $ali = $this->employee();
        $advance = fn (array $extra) => $this->api('POST', 'advances', $extra + [
            'employee_id' => $ali->id, 'kind' => 'advance', 'recovery_type' => 'full',
            'amount' => 6_000_00, 'advanced_on' => '2026-09-29',
        ]);

        // Cash in Hand is empty: a cash advance asks first.
        $advance(['payment_method' => 'cash'])->assertStatus(422)->assertJsonPath('confirm', 'confirm_overdraw');
        $advance(['payment_method' => 'cash', 'confirm_overdraw' => true])->assertCreated();

        // From the bank it credits the bank.
        $reference = $advance(['payment_method' => 'bank'])->assertCreated()->json('data.reference');
        $credit = JournalEntry::where('credit', '>', 0)->whereHas('account', fn ($q) => $q->where('code', LedgerService::ACC_BANK))->exists();
        $this->assertTrue($credit, "Advance {$reference} should credit the bank");
    }

    /* ---- HR-019 ---------------------------------------------------------- */

    /**
     * HR-020: a deleted advance/loan keeps its number; the next one never
     * reuses it, so one reference in the journal means one advance.
     */
    public function test_a_deleted_advance_number_is_never_reused(): void
    {
        $employee = $this->employee('QA5-Joiner');
        $issue = fn (string $kind) => app(AdvanceService::class)->issue($employee, [
            'branch_id' => $employee->branch_id,
            'kind' => $kind,
            'recovery_type' => Advance::RECOVERY_FULL,
            'amount' => 500_00,
            'advanced_on' => '2026-09-29',
            'payment_method' => 'cash',
            'created_by' => $this->user->id,
        ]);

        $first = $issue(Advance::KIND_ADVANCE);
        $this->assertSame('ADV-0001', $first->reference);
        $this->api('DELETE', "advances/{$first->id}")->assertOk();

        $this->assertSame('ADV-0002', $issue(Advance::KIND_ADVANCE)->reference);

        // Loans have their own sequence, with the same guarantee.
        $loan = $issue(Advance::KIND_LOAN);
        $this->assertSame('LOAN-0001', $loan->reference);
        $this->api('DELETE', "advances/{$loan->id}")->assertOk();

        // A number deleted before the sequence was recorded is still known
        // from the journal, which keeps naming it.
        \App\Models\Setting::withoutGlobalScopes()->where('key', 'sequence.'.Advance::KIND_LOAN)->delete();

        $this->assertSame('LOAN-0002', $issue(Advance::KIND_LOAN)->reference);
    }

    public function test_deleting_an_unrecovered_advance_reverses_its_journal(): void
    {
        $employee = $this->employee('QA4-Joiner');
        $advance = app(AdvanceService::class)->issue($employee, [
            'branch_id' => $employee->branch_id,
            'kind' => Advance::KIND_LOAN,
            'recovery_type' => Advance::RECOVERY_INSTALMENT,
            'installments_total' => 3,
            'amount' => 1_200_00,
            'advanced_on' => '2026-09-29',
            'payment_method' => 'cash',
            'created_by' => $this->user->id,
        ]);
        $original = JournalEntry::where('source_type', Advance::class)
            ->where('source_id', $advance->id)
            ->get();
        $reference = $original->firstOrFail()->reference;

        $this->api('DELETE', "advances/{$advance->id}")
            ->assertOk()
            ->assertJsonPath('message', 'Deleted and journal reversed.')
            ->assertJsonPath('meta.journal_reference', fn ($value) => is_string($value));

        $this->assertDatabaseMissing('advances', ['id' => $advance->id]);

        $reloadedOriginal = JournalEntry::where('reference', $reference)->get();
        $mirror = JournalEntry::where('reversal_of', $reference)->with('account')->get();

        $this->assertCount(2, $mirror);
        $this->assertTrue($reloadedOriginal->every(fn (JournalEntry $line) => $line->reversed_at !== null));
        $this->assertTrue($mirror->every(fn (JournalEntry $line) => $line->entry_type === JournalEntry::TYPE_REVERSAL));

        foreach ($original->load('account') as $line) {
            $mirrored = $mirror->firstWhere('account.code', $line->account->code);
            $this->assertNotNull($mirrored);
            $this->assertSame((int) $line->debit, (int) $mirrored->credit);
            $this->assertSame((int) $line->credit, (int) $mirrored->debit);
        }
    }

    /* ---- HR-018 ---------------------------------------------------------- */

    public function test_repeated_advance_submission_with_the_same_key_is_replayed(): void
    {
        $employee = $this->employee('QA4-Idempotent');
        $payload = [
            'employee_id' => $employee->id,
            'kind' => Advance::KIND_LOAN,
            'recovery_type' => Advance::RECOVERY_INSTALMENT,
            'installments_total' => 7,
            'amount' => 1_200_00,
            'advanced_on' => '2026-10-05',
            'payment_method' => 'bank',
        ];

        $request = fn () => $this->actingAs($this->user, 'user')
            ->withHeader('Idempotency-Key', 'hr018-advance-repeat')
            ->postJson('/api/v1/hr/advances', $payload);

        $request()->assertCreated();
        $request()->assertCreated()->assertHeader('Idempotent-Replayed', 'true');

        $this->assertSame(1, Advance::where('employee_id', $employee->id)->count());
        $this->assertSame(
            1,
            JournalEntry::where('source_type', Advance::class)
                ->where('source_id', Advance::where('employee_id', $employee->id)->value('id'))
                ->distinct('reference')
                ->count('reference'),
        );
    }

    public function test_repeated_salary_assignment_and_capital_submission_are_replayed(): void
    {
        $employee = $this->employee('QA4-Idempotent-Entries');
        $component = SalaryComponent::create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $employee->branch_id,
            'name' => 'QA-Idempotent Tax',
            'code' => 'QA-IDEMPOTENT-TAX',
            'type' => SalaryComponent::TYPE_DEDUCTION,
            'category' => 'statutory',
            'is_active' => true,
        ]);
        $assignment = [
            'salary_component_id' => $component->id,
            'calc_type' => EmployeeSalaryComponent::CALC_PERCENTAGE,
            'value' => 10,
            'is_active' => true,
        ];
        $assign = fn () => $this->actingAs($this->user, 'user')
            ->withHeader('Idempotency-Key', 'hr018-salary-repeat')
            ->postJson("/api/v1/hr/employees/{$employee->id}/components", $assignment);

        $assign()->assertCreated();
        $assign()->assertCreated()->assertHeader('Idempotent-Replayed', 'true');

        $this->assertSame(1, EmployeeSalaryComponent::where('employee_id', $employee->id)
            ->where('salary_component_id', $component->id)
            ->count());

        $investment = [
            'cash_account_code' => '1120',
            'business_date' => '2026-10-05',
            'amount' => 100_00,
            'note' => 'HR-018 idempotency test',
        ];
        $invest = fn () => $this->actingAs($this->user, 'user')
            ->withHeader('Idempotency-Key', 'hr018-capital-repeat')
            ->postJson('/api/v1/accounting/capital/invest', $investment);

        $invest()->assertCreated();
        $invest()->assertCreated()->assertHeader('Idempotent-Replayed', 'true');

        $this->assertSame(
            1,
            JournalEntry::where('entry_type', JournalEntry::TYPE_INVESTMENT)
                ->distinct('reference')
                ->count('reference'),
        );
    }

    /* ---- HR-010 ---------------------------------------------------------- */

    public function test_shift_and_salary_component_names_are_unique(): void
    {
        $this->api('POST', 'shifts', ['name' => 'QA-Day', 'starts_at' => '09:00', 'ends_at' => '17:00'])->assertCreated();
        $this->api('POST', 'shifts', ['name' => 'qa-day', 'starts_at' => '10:00', 'ends_at' => '18:00'])
            ->assertStatus(422)->assertJsonValidationErrors('name');

        $component = ['type' => 'earning', 'category' => 'allowance'];
        $this->api('POST', 'salary-components', ['name' => 'QA-Transport'] + $component)->assertCreated();
        $this->api('POST', 'salary-components', ['name' => 'qa-transport'] + $component)
            ->assertStatus(422)->assertJsonValidationErrors('name');
    }

    /* ---- HR-011 ---------------------------------------------------------- */

    public function test_a_salary_has_a_ceiling(): void
    {
        $ali = $this->employee();
        $this->api('POST', "employees/{$ali->id}/salary", [
            'pay_type' => 'monthly', 'base_amount' => 99_999_999_999_99, 'effective_from' => '2026-10-01',
        ])->assertStatus(422)->assertJsonValidationErrors('base_amount');
    }

    /* ---- HR-012 ---------------------------------------------------------- */

    public function test_the_staff_list_gives_the_position_label(): void
    {
        $this->employee();
        $row = collect($this->api('GET', 'employees')->assertOk()->json('data'))->firstWhere('position', 'waiter');
        $this->assertSame('Waiter', $row['position_label'] ?? null);
    }
}
