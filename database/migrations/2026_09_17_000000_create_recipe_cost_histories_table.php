<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Recipe lines are replaced on save, so keep the cost snapshot before
        // that history is lost. Rows are append-only: one row per cost change.
        Schema::create('recipe_cost_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('recipe_id')->constrained('recipes')->cascadeOnDelete();
            $table->bigInteger('cost')->default(0);
            $table->bigInteger('selling_price')->nullable();
            $table->timestamp('changed_at')->index();
            $table->timestamps();

            $table->index(['tenant_id', 'recipe_id', 'changed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recipe_cost_histories');
    }
};
