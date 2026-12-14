<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Two things a run needs beyond "who is in it".
     *
     * WHAT KIND it is: a regular run works the salary out from attendance,
     * commission and components; a bonus run pays one amount per person and
     * nothing else, so an Eid payout never has to pretend to be a salary.
     *
     * WHEN IT HITS THE BOOKS: a restaurant that pays cash usually wants the
     * salary expense on the day the money leaves, not when the run is
     * approved. `post_on_approval` keeps the accrual for anyone who wants it.
     */
    public function up(): void
    {
        Schema::table('payroll_runs', function (Blueprint $table) {
            // regular | bonus
            $table->string('run_type', 20)->default('regular')->after('number');
            // employee_id => paisa, for a bonus run
            $table->json('bonus_amounts')->nullable()->after('advance_opt_outs');
        });

        Schema::table('payroll_settings', function (Blueprint $table) {
            $table->boolean('post_on_approval')->default(false)->after('auto_advance');
        });
    }

    public function down(): void
    {
        Schema::table('payroll_settings', function (Blueprint $table) {
            $table->dropColumn('post_on_approval');
        });

        Schema::table('payroll_runs', function (Blueprint $table) {
            $table->dropColumn(['run_type', 'bonus_amounts']);
        });
    }
};
