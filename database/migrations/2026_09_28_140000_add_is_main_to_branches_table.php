<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('branches', 'is_main')) {
            Schema::table('branches', function (Blueprint $table) {
                $table->boolean('is_main')->default(false)->after('code');
            });
        }

        DB::table('branches')
            ->whereRaw('UPPER(code) = ?', ['MAIN'])
            ->update(['is_main' => true]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('branches', 'is_main')) {
            Schema::table('branches', function (Blueprint $table) {
                $table->dropColumn('is_main');
            });
        }
    }
};