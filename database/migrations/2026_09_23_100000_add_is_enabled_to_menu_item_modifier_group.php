<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An assignment and its item-level availability are different things:
     * turning a group off while editing an item must not erase the assignment.
     */
    public function up(): void
    {
        Schema::table('menu_item_modifier_group', function (Blueprint $table) {
            $table->boolean('is_enabled')->default(true)->after('is_required');
        });
    }

    public function down(): void
    {
        Schema::table('menu_item_modifier_group', function (Blueprint $table) {
            $table->dropColumn('is_enabled');
        });
    }
};
