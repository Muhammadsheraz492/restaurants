<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_owner')->default(false)->after('is_active');
        });

        $ownerIds = DB::table('users')
            ->whereNotNull('tenant_id')
            ->groupBy('tenant_id')
            ->selectRaw('MIN(id) as id')
            ->pluck('id');

        DB::table('users')->whereIn('id', $ownerIds)->update(['is_owner' => true]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('is_owner');
        });
    }
};