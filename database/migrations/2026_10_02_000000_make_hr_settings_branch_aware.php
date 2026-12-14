<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_settings', function (Blueprint $table): void {
            $table->dropForeign(['tenant_id']);
            $table->dropUnique(['tenant_id']);
            $table->foreignId('branch_id')->nullable()->after('tenant_id')->constrained('branches')->nullOnDelete();
            $table->unique(['tenant_id', 'branch_id']);
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
        });

        Schema::table('payroll_settings', function (Blueprint $table): void {
            $table->dropForeign(['tenant_id']);
            $table->dropUnique(['tenant_id']);
            $table->foreignId('branch_id')->nullable()->after('tenant_id')->constrained('branches')->nullOnDelete();
            $table->unique(['tenant_id', 'branch_id']);
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('attendance_settings', function (Blueprint $table): void {
            $table->dropForeign(['branch_id']);
            $table->dropUnique(['tenant_id', 'branch_id']);
            $table->dropColumn('branch_id');
            $table->dropForeign(['tenant_id']);
            $table->unique('tenant_id');
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
        });

        Schema::table('payroll_settings', function (Blueprint $table): void {
            $table->dropForeign(['branch_id']);
            $table->dropUnique(['tenant_id', 'branch_id']);
            $table->dropColumn('branch_id');
            $table->dropForeign(['tenant_id']);
            $table->unique('tenant_id');
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
        });
    }
};
