<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->unique()->constrained('tenants')->cascadeOnDelete();

            $table->unsignedTinyInteger('working_days_per_month')->default(26);
            $table->decimal('working_hours_per_day', 4, 2)->default(8);
            $table->decimal('overtime_multiplier', 4, 2)->default(1.5);

            $table->boolean('pay_overtime')->default(true);
            $table->boolean('pay_leave_days')->default(true);
            $table->boolean('pay_day_off_days')->default(true);
            $table->boolean('recover_advances')->default(true);
            // A payslip that would be negative becomes an advance instead.
            $table->boolean('auto_advance')->default(true);

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_settings');
    }
};
