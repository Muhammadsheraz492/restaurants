<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance', function (Blueprint $table) {
            $table->string('clock_in_method', 20)->nullable()->after('clock_out');
            $table->string('clock_out_method', 20)->nullable()->after('clock_in_method');
            $table->unsignedInteger('work_minutes')->default(0)->after('status');
            $table->unsignedInteger('break_minutes')->default(0)->after('work_minutes');
            $table->unsignedInteger('early_leave_minutes')->default(0)->after('late_minutes');
            $table->unsignedInteger('overtime_minutes')->default(0)->after('early_leave_minutes');
            $table->boolean('is_manual_entry')->default(false)->after('notes');
            $table->foreignId('edited_by')->nullable()->after('is_manual_entry')->constrained('users')->nullOnDelete();
            $table->timestamp('edited_at')->nullable()->after('edited_by');
            $table->index(['employee_id', 'business_date']);
        });
    }

    public function down(): void
    {
        Schema::table('attendance', function (Blueprint $table) {
            $table->dropIndex(['employee_id', 'business_date']);
            $table->dropConstrainedForeignId('edited_by');
            $table->dropColumn([
                'clock_in_method', 'clock_out_method', 'work_minutes', 'break_minutes',
                'early_leave_minutes', 'overtime_minutes', 'is_manual_entry', 'edited_at',
            ]);
        });
    }
};
