<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_settings', function (Blueprint $table) {
            $table->unsignedSmallInteger('grace_minutes')->default(15)->after('working_hours');
            $table->unsignedSmallInteger('overtime_after_minutes')->default(30)->after('grace_minutes');
        });
    }

    public function down(): void
    {
        Schema::table('attendance_settings', function (Blueprint $table) {
            $table->dropColumn(['grace_minutes', 'overtime_after_minutes']);
        });
    }
};
