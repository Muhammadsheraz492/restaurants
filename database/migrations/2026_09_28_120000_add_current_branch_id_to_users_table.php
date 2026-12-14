<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'current_branch_id')) {
            Schema::table('users', function (Blueprint $table) {
                $table->foreignId('current_branch_id')
                    ->nullable()
                    ->after('branch_id')
                    ->constrained('branches')
                    ->nullOnDelete();
                $table->index('current_branch_id');
            });
        }

        DB::table('users')
            ->whereNull('current_branch_id')
            ->whereNotNull('branch_id')
            ->update(['current_branch_id' => DB::raw('branch_id')]);
    }

    public function down(): void
    {
        if (! Schema::hasColumn('users', 'current_branch_id')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['current_branch_id']);
            $table->dropIndex(['current_branch_id']);
            $table->dropColumn('current_branch_id');
        });
    }
};
