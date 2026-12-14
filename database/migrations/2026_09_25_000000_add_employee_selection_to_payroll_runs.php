<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Who a run pays.
     *
     * A run used to sweep up every active employee. Now the person starting it
     * ticks who is in, which has to be remembered: recalculating a draft must
     * rebuild the SAME people, not whoever happens to be active today.
     *
     * `advance_opt_outs` holds the employees whose advance is not recovered by
     * this run — the "skip it this month" tick on the new-run screen.
     */
    public function up(): void
    {
        Schema::table('payroll_runs', function (Blueprint $table) {
            // all | selected
            $table->string('target_scope', 20)->default('all')->after('status');
            $table->json('employee_ids')->nullable()->after('target_scope');
            $table->json('advance_opt_outs')->nullable()->after('employee_ids');
        });
    }

    public function down(): void
    {
        Schema::table('payroll_runs', function (Blueprint $table) {
            $table->dropColumn(['target_scope', 'employee_ids', 'advance_opt_outs']);
        });
    }
};
