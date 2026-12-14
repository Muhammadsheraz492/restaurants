<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->unique()->constrained('tenants')->cascadeOnDelete();
            $table->time('business_start_time')->default('09:00:00');
            $table->time('business_end_time')->default('17:00:00');
            $table->decimal('working_hours', 4, 2)->default(8);
            $table->boolean('allow_early_checkin')->default(true);
            $table->boolean('allow_early_checkout')->default(true);
            $table->boolean('calculate_overtime')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_settings');
    }
};
