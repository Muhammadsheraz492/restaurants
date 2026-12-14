<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('riders', 'employee_id')) {
            Schema::table('riders', function (Blueprint $table) {
                $table->foreignId('employee_id')->nullable()->after('user_id')->constrained('employees')->nullOnDelete();
                $table->index(['tenant_id', 'employee_id'], 'riders_tenant_employee_index');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('riders', 'employee_id')) {
            Schema::table('riders', function (Blueprint $table) {
                $table->dropIndex('riders_tenant_employee_index');
                $table->dropForeign(['employee_id']);
                $table->dropColumn('employee_id');
            });
        }
    }
};