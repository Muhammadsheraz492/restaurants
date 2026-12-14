<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dining_tables', function (Blueprint $table) {
            $table->unique(
                ['tenant_id', 'floor_id', 'number'],
                'dining_tables_tenant_floor_number_unique',
            );
        });
    }

    public function down(): void
    {
        Schema::table('dining_tables', function (Blueprint $table) {
            $table->dropUnique('dining_tables_tenant_floor_number_unique');
        });
    }
};
