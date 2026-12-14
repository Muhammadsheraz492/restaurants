<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the line WOULD have cost at menu price.
 *
 * A price rule does not write a discount onto the line — it lowers unit_price
 * and records which rule did it — so there was no way to say what a deal
 * actually gave away: the discount reports summed line_discount, which is 0 on
 * every rule-priced line. Snapshotting the pre-rule price makes the giveaway
 * (list − charged) × qty, measurable against the menu as it stood at the sale
 * rather than against a variant price that may have moved since.
 *
 * Nullable: lines sold before this column existed have no list price to give,
 * and are read back as "no giveaway recorded" rather than as a guess.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->bigInteger('list_unit_price')->nullable()->after('unit_price');
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn('list_unit_price');
        });
    }
};
