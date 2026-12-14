<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Advances grow up into advances AND loans.
     *
     * An advance is taken back from the next payslip in one go; a loan is
     * spread over instalments. Both are the same thing to the books — money
     * out now, recovered later — so they share a table and differ by `kind`.
     *
     * `deduction_history` is what makes recalculating a draft safe: it records
     * which payslip took what, so reversing a rebuild puts back exactly that
     * and never guesses from the balance.
     */
    public function up(): void
    {
        Schema::table('advances', function (Blueprint $table) {
            $table->string('reference', 30)->nullable()->after('id');
            // advance | loan
            $table->string('kind', 20)->default('advance')->after('employee_id');
            // full (next payslip takes it all) | installment
            $table->string('recovery_type', 20)->default('full')->after('kind');

            $table->bigInteger('installment_amount')->nullable()->after('recovery_type');
            $table->unsignedSmallInteger('installments_total')->default(1)->after('installment_amount');
            $table->unsignedSmallInteger('installments_left')->default(1)->after('installments_total');

            // Issue it now, start taking it back later.
            $table->date('starts_on')->nullable()->after('advanced_on');
            // Every recovery: the payslip, the amount, the balance after.
            $table->json('deduction_history')->nullable()->after('recovered_amount');

            // Set when a negative payslip created it.
            $table->foreignId('payroll_run_id')->nullable()->after('deduction_history')
                ->constrained('payroll_runs')->nullOnDelete();
            $table->timestamp('completed_at')->nullable()->after('status');

            $table->index(['tenant_id', 'kind', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('advances', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'kind', 'status']);
            $table->dropConstrainedForeignId('payroll_run_id');
            $table->dropColumn([
                'reference', 'kind', 'recovery_type', 'installment_amount',
                'installments_total', 'installments_left', 'starts_on',
                'deduction_history', 'completed_at',
            ]);
        });
    }
};
