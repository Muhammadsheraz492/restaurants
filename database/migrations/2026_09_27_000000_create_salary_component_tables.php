<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Salary components: the building blocks of a pay packet beyond base pay.
     *
     * A component is defined once per tenant ("House Rent", "Late fine") and
     * then assigned to individual people, each with their own amount — a flat
     * figure, or a percentage of their base pay. That is what lets two waiters
     * on the same salary take home different money without anything being
     * hard-coded.
     *
     * A BONUS is simply an earning assigned for one month: valid_from and
     * valid_to inside that period. A fine is the same with type `deduction`.
     * No separate machinery, one place to look.
     *
     * Earnings are paid in full whatever the attendance says — an allowance is
     * a monthly promise, not something absence eats into. Only base pay is
     * pro-rated.
     */
    public function up(): void
    {
        Schema::create('salary_components', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('name');
            $table->string('code', 30);
            // earning adds to gross, deduction comes off it
            $table->string('type', 20);
            // allowance | statutory | fine | bonus | other — a label, so a
            // restaurant can group its own way without a migration.
            $table->string('category', 30)->default('allowance');
            $table->boolean('is_active')->default(true);
            $table->string('description')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['tenant_id', 'code']);
            $table->index(['tenant_id', 'type', 'is_active']);
        });

        Schema::create('employee_salary_components', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->foreignId('salary_component_id')->constrained('salary_components')->cascadeOnDelete();

            // fixed (paisa) | percentage (of base pay)
            $table->string('calc_type', 20)->default('fixed');
            $table->bigInteger('value')->default(0);

            // Dates are what make a one-off possible: a bonus for September is
            // assigned from the 1st to the 30th.
            $table->date('valid_from')->nullable();
            $table->date('valid_to')->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('notes')->nullable();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['employee_id', 'is_active'], 'emp_salary_component_active');
        });

        // What a payslip actually paid, snapshotted, so an old one always
        // explains itself even after a component is renamed or removed.
        Schema::create('payroll_line_components', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('payroll_line_id')->constrained('payroll_lines')->cascadeOnDelete();
            $table->foreignId('salary_component_id')->nullable()->constrained('salary_components')->nullOnDelete();

            $table->string('name');
            $table->string('type', 20);
            $table->string('calc_type', 20)->default('fixed');
            $table->bigInteger('value')->default(0);
            $table->bigInteger('amount')->default(0);
            $table->timestamps();

            $table->index('payroll_line_id');
        });

        Schema::table('payroll_lines', function (Blueprint $table) {
            // The two component totals, alongside the existing money columns.
            $table->bigInteger('earnings_total')->default(0)->after('commission_pay');
            $table->bigInteger('deductions_total')->default(0)->after('earnings_total');
        });
    }

    public function down(): void
    {
        Schema::table('payroll_lines', function (Blueprint $table) {
            $table->dropColumn(['earnings_total', 'deductions_total']);
        });

        Schema::dropIfExists('payroll_line_components');
        Schema::dropIfExists('employee_salary_components');
        Schema::dropIfExists('salary_components');
    }
};
