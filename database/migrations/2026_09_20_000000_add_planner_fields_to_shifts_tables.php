<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shifts', function (Blueprint $table) {
            $table->string('code', 20)->nullable()->after('name');
            $table->string('color', 7)->default('#3b82f6')->after('break_minutes');
            $table->softDeletes();
        });

        Schema::table('shift_assignments', function (Blueprint $table) {
            $table->foreignId('shift_id')->nullable()->change();
            $table->boolean('is_day_off')->default(false)->after('business_date');
            $table->foreignId('assigned_by')->nullable()->after('notes')->constrained('users')->nullOnDelete();
            $table->index(['employee_id', 'business_date']);
        });
    }

    public function down(): void
    {
        Schema::table('shift_assignments', function (Blueprint $table) {
            $table->dropIndex(['employee_id', 'business_date']);
            $table->dropConstrainedForeignId('assigned_by');
            $table->dropColumn('is_day_off');
        });

        Schema::table('shifts', function (Blueprint $table) {
            $table->dropSoftDeletes();
            $table->dropColumn(['code', 'color']);
        });
    }
};
