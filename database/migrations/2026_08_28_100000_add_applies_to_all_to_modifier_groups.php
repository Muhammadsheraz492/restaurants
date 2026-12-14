<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A modifier group is normally attached to individual products through
     * `menu_item_modifier_group`. This flag lets a group opt out of that list
     * and apply to EVERY product instead, so a shop-wide add-on (drinks,
     * packing charge) does not have to be re-attached each time a new product
     * is created.
     */
    public function up(): void
    {
        Schema::table('modifier_groups', function (Blueprint $table) {
            $table->boolean('applies_to_all')->default(false)->after('selection_type');
        });
    }

    public function down(): void
    {
        Schema::table('modifier_groups', function (Blueprint $table) {
            $table->dropColumn('applies_to_all');
        });
    }
};
