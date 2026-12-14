<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payroll_lines', function (Blueprint $table) {
            $table->string('salary_type', 20)->default('fixed')->after('pay_type');
            $table->decimal('working_days', 8, 2)->default(0)->after('salary_type');
            $table->decimal('days_absent', 8, 2)->default(0)->after('days_worked');
            $table->decimal('days_leave', 8, 2)->default(0)->after('days_absent');
            $table->decimal('days_off', 8, 2)->default(0)->after('days_leave');
            $table->bigInteger('base_rate')->default(0)->after('base_pay');
            $table->bigInteger('hourly_rate')->default(0)->after('base_rate');
            $table->decimal('overtime_multiplier', 4, 2)->default(0)->after('overtime_pay');
            $table->bigInteger('commission_pay')->default(0)->after('overtime_multiplier');
            $table->bigInteger('minimum_topup')->default(0)->after('commission_pay');
        });

        Schema::table('payroll_runs', function (Blueprint $table) {
            $table->timestamp('paid_at')->nullable()->after('posted_by');
            $table->foreignId('paid_by')->nullable()->after('paid_at')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('payroll_runs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('paid_by');
            $table->dropColumn('paid_at');
        });

        Schema::table('payroll_lines', function (Blueprint $table) {
            $table->dropColumn([
                'salary_type', 'working_days', 'days_absent', 'days_leave', 'days_off',
                'base_rate', 'hourly_rate', 'overtime_multiplier', 'commission_pay', 'minimum_topup',
            ]);
        });
    }
};
