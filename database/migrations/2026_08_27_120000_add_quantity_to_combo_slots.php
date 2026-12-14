<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How many of the chosen item a combo slot yields.
 *
 * Without this, "a deal with two of the same pizza" has no way to be expressed:
 * a slot is one choice, and adding the same variant twice as two OPTIONS just
 * means "pick one of these two identical things" — which is why such a combo
 * only ever sent one pizza to the kitchen.
 *
 * `quantity` says "this slot yields N of whatever is picked", so a 2-person deal
 * is one slot named "Pizza" with quantity 2, and a family deal can be one slot
 * of 2 pizzas plus one slot of 4 drinks. Defaults to 1, so every existing combo
 * behaves exactly as it did.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('combo_slots', function (Blueprint $table) {
            $table->unsignedSmallInteger('quantity')->default(1)->after('max_choices');
        });
    }

    public function down(): void
    {
        Schema::table('combo_slots', function (Blueprint $table) {
            $table->dropColumn('quantity');
        });
    }
};
