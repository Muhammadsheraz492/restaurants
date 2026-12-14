<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Staff. An employee may or may not have a login: a kitchen porter is
        // paid but never signs in, so user_id is nullable.
        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('code')->nullable();
            $table->string('name');
            $table->string('phone')->nullable();
            $table->string('cnic')->nullable();
            $table->string('designation')->nullable();
            $table->date('joined_on')->nullable();
            $table->date('left_on')->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('notes')->nullable();
            $table->timestamps();
        });

        // What someone is paid, and how. Effective-dated so a raise is a new row
        // rather than an edit that would silently rewrite past payroll.
        Schema::create('salary_structures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            // monthly | daily | hourly
            $table->string('pay_type')->default('monthly');
            // Base pay in whole paisa, per the pay_type period.
            $table->bigInteger('base_amount')->default(0);
            $table->bigInteger('housing_allowance')->default(0);
            $table->bigInteger('transport_allowance')->default(0);
            $table->bigInteger('other_allowance')->default(0);
            // Paid per hour beyond the shift, in paisa.
            $table->bigInteger('overtime_hourly')->default(0);
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->timestamps();
        });

        // Named working patterns: Morning 10:00-18:00, Night 18:00-02:00.
        Schema::create('shifts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('name');
            $table->time('starts_at');
            $table->time('ends_at');
            // Unpaid break inside the shift.
            $table->unsignedSmallInteger('break_minutes')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // Who is on which shift on which day — the roster.
        Schema::create('shift_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('shift_id')->constrained('shifts')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->date('business_date')->index();
            $table->string('notes')->nullable();
            $table->timestamps();
        });

        // Clock in/out per business day. hours_worked is stored so payroll and
        // the reports never re-derive it from timestamps.
        Schema::create('attendance', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->foreignId('shift_id')->nullable()->constrained('shifts')->nullOnDelete();
            $table->date('business_date')->index();
            $table->timestamp('clock_in')->nullable();
            $table->timestamp('clock_out')->nullable();
            // present | absent | leave | half_day
            $table->string('status')->default('present');
            $table->decimal('hours_worked', 8, 2)->default(0);
            $table->decimal('overtime_hours', 8, 2)->default(0);
            $table->unsignedSmallInteger('late_minutes')->default(0);
            $table->string('notes')->nullable();
            $table->timestamps();
        });

        // Money paid to staff ahead of payday, recovered from a later run.
        Schema::create('advances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->date('advanced_on');
            $table->bigInteger('amount');
            $table->bigInteger('recovered_amount')->default(0);
            // outstanding | recovered | written_off
            $table->string('status')->default('outstanding');
            $table->string('reason')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // Anything withheld: fines, loans, absence. Recurring rows repeat every
        // run until they are switched off.
        Schema::create('deductions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->string('type');              // fine | loan | absence | other
            $table->string('description')->nullable();
            $table->bigInteger('amount');
            $table->date('effective_on');
            $table->boolean('is_recurring')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // One payroll period. Posting it locks the lines and writes the journal.
        Schema::create('payroll_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('number');
            $table->date('period_start');
            $table->date('period_end');
            // draft | posted | paid | cancelled
            $table->string('status')->default('draft');
            $table->bigInteger('gross_total')->default(0);
            $table->bigInteger('deduction_total')->default(0);
            $table->bigInteger('net_total')->default(0);
            $table->timestamp('posted_at')->nullable();
            $table->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('notes')->nullable();
            $table->timestamps();
        });

        // One employee's pay for that period, with every figure snapshotted so a
        // later salary change never rewrites history.
        Schema::create('payroll_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('payroll_run_id')->constrained('payroll_runs')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->string('employee_name');
            $table->string('pay_type')->default('monthly');
            $table->decimal('days_worked', 8, 2)->default(0);
            $table->decimal('hours_worked', 8, 2)->default(0);
            $table->decimal('overtime_hours', 8, 2)->default(0);
            $table->bigInteger('base_pay')->default(0);
            $table->bigInteger('allowances')->default(0);
            $table->bigInteger('overtime_pay')->default(0);
            $table->bigInteger('gross_pay')->default(0);
            $table->bigInteger('advance_recovered')->default(0);
            $table->bigInteger('deductions')->default(0);
            $table->bigInteger('net_pay')->default(0);
            $table->string('notes')->nullable();
            $table->timestamps();
        });

        // The chart of accounts. Seeded per tenant by ChartOfAccountsSeeder,
        // which lays out a restaurant-shaped default (1000 assets .. 8000 tax)
        // as a two-level tree: `is_header` rows group, leaf rows are posted to.
        Schema::create('accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            // Parent group. Null on the top-level headers.
            $table->foreignId('parent_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->string('code');
            $table->string('name');
            $table->string('description')->nullable();
            // asset | liability | equity | income | expense
            $table->string('type');
            // Finer classification the reports and the posting code key off:
            // 'accounts_payable', 'inventory', 'cash', 'bank', 'input_tax', ...
            // Free-form string rather than an enum so a tenant-specific account
            // can be added without a migration.
            $table->string('subtype')->nullable();
            // Which side increases this account. Mostly implied by `type`, but
            // contra accounts (accumulated depreciation, purchase returns) run
            // the other way, and the trial balance needs to know.
            $table->string('normal_balance')->default('debit');
            $table->unsignedSmallInteger('level')->default(1);
            // A grouping row. Nothing is ever posted to it — its balance is the
            // sum of its children.
            $table->boolean('is_header')->default(false);
            // Seeded by the system and referenced by the posting code, so it
            // cannot be deleted or have its code changed.
            $table->boolean('is_system')->default(false);
            // Real money the business holds — drives the cash-flow statement.
            $table->boolean('is_cash')->default(false);
            $table->boolean('is_bank_account')->default(false);
            $table->string('bank_name')->nullable();
            $table->string('bank_account_number')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'code']);
            $table->index(['tenant_id', 'type']);
            $table->index(['tenant_id', 'subtype']);
            $table->index(['tenant_id', 'parent_id']);
        });

        // Double-entry rows. Each posting writes a balanced pair (or set) sharing
        Schema::create('expense_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('name');
            $table->string('code')->nullable();
            // Which P&L bucket this lands in: operating | payroll | rent |
            // utilities | other. Drives the P&L summary grouping.
            $table->string('bucket')->default('operating');
            // Which chart-of-accounts line an expense in this category is
            // debited to. Null means "work it out from the bucket" — see
            // LedgerService::expenseAccountCode().
            $table->foreignId('account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // Money out that is not stock and not payroll.
        Schema::create('expenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('expense_category_id')->nullable()->constrained('expense_categories')->nullOnDelete();
            $table->string('number');
            $table->date('business_date')->index();
            $table->bigInteger('amount');
            $table->string('paid_to')->nullable();
            // cash | bank | cheque | other
            $table->string('payment_method')->default('cash');
            $table->string('reference')->nullable();
            $table->string('description')->nullable();
            // Set when the expense was paid out of the till, so the drawer
            // reconciles against it.
            $table->foreignId('cash_movement_id')->nullable()->constrained('cash_movements')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // one reference, so a period always sums to zero.
        Schema::create('journal_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('account_id')->constrained('accounts')->cascadeOnDelete();
            $table->date('business_date')->index();
            $table->string('reference');          // groups one posting together
            $table->string('description')->nullable();
            $table->bigInteger('debit')->default(0);
            $table->bigInteger('credit')->default(0);
            // What produced it: PayrollRun, Expense, Order...
            $table->string('source_type')->nullable();
            $table->string('source_id')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('journal_entries');
        Schema::dropIfExists('expenses');
        // expense_categories points at accounts, so it has to go first.
        Schema::dropIfExists('expense_categories');
        Schema::dropIfExists('accounts');
        Schema::dropIfExists('payroll_lines');
        Schema::dropIfExists('payroll_runs');
        Schema::dropIfExists('deductions');
        Schema::dropIfExists('advances');
        Schema::dropIfExists('attendance');
        Schema::dropIfExists('shift_assignments');
        Schema::dropIfExists('shifts');
        Schema::dropIfExists('salary_structures');
        Schema::dropIfExists('employees');
    }
};
