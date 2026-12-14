<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Floor names are selected by name throughout POS and the floor plan,
        // so the name must be unique inside a branch rather than across the
        // whole tenant. Nullable branch_id keeps legacy shared floors valid.
        // Rename any old duplicate floor name in one branch so the key fits.
        \App\Support\DeduplicateBeforeUnique::run('floors', 'name');

        Schema::table('floors', function (Blueprint $table) {
            $table->unique(
                ['tenant_id', 'branch_id', 'name'],
                'floors_tenant_branch_name_unique',
            );
            $table->index(
                ['tenant_id', 'branch_id', 'is_active'],
                'floors_tenant_branch_active_index',
            );
        });
    }

    public function down(): void
    {
        Schema::table('floors', function (Blueprint $table) {
            $table->dropIndex('floors_tenant_branch_active_index');
            $table->dropUnique('floors_tenant_branch_name_unique');
        });
    }
};
