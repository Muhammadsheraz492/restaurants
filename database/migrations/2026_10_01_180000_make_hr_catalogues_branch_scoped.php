<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Shift names and salary catalogues belong to a branch. Nullable keeps
     * older shared rows readable; all new records receive the active branch.
     */
    public function up(): void
    {
        // Older data can hold two shifts of one name in a branch (QA made
        // "QA-Day" twice before HR-010 refused it); rename them so the key fits.
        \App\Support\DeduplicateBeforeUnique::run('shifts', 'name');

        Schema::table('shifts', function (Blueprint $table): void {
            $table->unique(['tenant_id', 'branch_id', 'name'], 'shifts_tenant_branch_name_unique');
        });

        Schema::table('salary_components', function (Blueprint $table): void {
            $table->foreignId('branch_id')
                ->nullable()
                ->after('tenant_id')
                ->constrained('branches')
                ->nullOnDelete();
            $table->dropUnique('salary_components_tenant_id_code_unique');
            $table->unique(['tenant_id', 'branch_id', 'name'], 'salary_components_tenant_branch_name_unique');
            $table->unique(['tenant_id', 'branch_id', 'code'], 'salary_components_tenant_branch_code_unique');
            $table->index(['tenant_id', 'branch_id', 'type', 'is_active'], 'salary_components_branch_type_active');
        });

        Schema::table('employee_salary_components', function (Blueprint $table): void {
            $table->foreignId('branch_id')
                ->nullable()
                ->after('tenant_id')
                ->constrained('branches')
                ->nullOnDelete();
            $table->index(['tenant_id', 'branch_id', 'employee_id', 'is_active'], 'emp_salary_component_branch_active');
        });
    }

    public function down(): void
    {
        Schema::table('employee_salary_components', function (Blueprint $table): void {
            $table->dropForeign(['branch_id']);
            $table->dropIndex('emp_salary_component_branch_active');
            $table->dropColumn('branch_id');
        });

        Schema::table('salary_components', function (Blueprint $table): void {
            $table->dropForeign(['branch_id']);
            $table->dropUnique('salary_components_tenant_branch_code_unique');
            $table->dropUnique('salary_components_tenant_branch_name_unique');
            $table->dropIndex('salary_components_branch_type_active');
            $table->unique(['tenant_id', 'code']);
            $table->dropColumn('branch_id');
        });

        Schema::table('shifts', function (Blueprint $table): void {
            $table->dropUnique('shifts_tenant_branch_name_unique');
        });
    }
};
