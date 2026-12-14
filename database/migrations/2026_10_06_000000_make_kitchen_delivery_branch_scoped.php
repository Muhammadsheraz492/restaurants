<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Stations already carry branch_id. Zones and riders did not, so add the
     * same nullable column convention used elsewhere: old null rows remain
     * shared/readable, while all new writes are stamped with the active branch.
     */
    public function up(): void
    {
        // Stations already carry a branch: rename any old duplicate name or
        // code in one branch so the unique keys below can be added.
        \App\Support\DeduplicateBeforeUnique::run('stations', 'name');
        \App\Support\DeduplicateBeforeUnique::run('stations', 'code', 'code');

        Schema::table('stations', function (Blueprint $table): void {
            $table->unique(['tenant_id', 'branch_id', 'name'], 'stations_tenant_branch_name_unique');
            $table->unique(['tenant_id', 'branch_id', 'code'], 'stations_tenant_branch_code_unique');
        });

        Schema::table('delivery_zones', function (Blueprint $table): void {
            $table->foreignId('branch_id')
                ->nullable()
                ->after('tenant_id')
                ->constrained('branches')
                ->nullOnDelete();
            $table->unique(['tenant_id', 'branch_id', 'name'], 'delivery_zones_tenant_branch_name_unique');
            $table->unique(['tenant_id', 'branch_id', 'code'], 'delivery_zones_tenant_branch_code_unique');
            $table->index(['tenant_id', 'branch_id', 'is_active'], 'delivery_zones_branch_active_index');
        });

        Schema::table('riders', function (Blueprint $table): void {
            $table->foreignId('branch_id')
                ->nullable()
                ->after('tenant_id')
                ->constrained('branches')
                ->nullOnDelete();
            $table->unique(['tenant_id', 'branch_id', 'employee_id'], 'riders_tenant_branch_employee_unique');
            $table->index(['tenant_id', 'branch_id', 'is_active'], 'riders_branch_active_index');
        });
    }

    public function down(): void
    {
        Schema::table('riders', function (Blueprint $table): void {
            $table->dropUnique('riders_tenant_branch_employee_unique');
            $table->dropIndex('riders_branch_active_index');
            $table->dropForeign(['branch_id']);
            $table->dropColumn('branch_id');
        });

        Schema::table('delivery_zones', function (Blueprint $table): void {
            $table->dropUnique('delivery_zones_tenant_branch_code_unique');
            $table->dropUnique('delivery_zones_tenant_branch_name_unique');
            $table->dropIndex('delivery_zones_branch_active_index');
            $table->dropForeign(['branch_id']);
            $table->dropColumn('branch_id');
        });

        Schema::table('stations', function (Blueprint $table): void {
            $table->dropUnique('stations_tenant_branch_code_unique');
            $table->dropUnique('stations_tenant_branch_name_unique');
        });
    }
};
