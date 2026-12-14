<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('branch_user')) {
            Schema::create('branch_user', function (Blueprint $table) {
                $table->id();
                $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->boolean('is_default')->default(false);
                $table->timestamps();

                $table->unique(['branch_id', 'user_id']);
                $table->index(['user_id', 'is_default']);
            });
        }
        DB::table('users')
            ->whereNotNull('branch_id')
            ->orderBy('id')
            ->chunkById(500, function ($users): void {
                $now = now();
                $rows = $users->map(fn ($user) => [
                    'branch_id' => $user->branch_id,
                    'user_id' => $user->id,
                    'is_default' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all();

                if ($rows !== []) {
                    DB::table('branch_user')->insertOrIgnore($rows);
                }
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('branch_user');
    }
};