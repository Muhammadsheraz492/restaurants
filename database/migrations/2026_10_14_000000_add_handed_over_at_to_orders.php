<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When a paid takeaway, dine-in or delivery order was dispatched.
 *
 * Paid is not "done": the food may still be on its way to the guest, so
 * the till keeps it on its live list until the cashier dispatches it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('handed_over_at')->nullable()->after('completed_at');
        });

        // Everything already rung up has long since gone out the door; without
        // this every past order would reappear on the live list.
        DB::table('orders')
            ->whereIn('order_type', ['takeaway', 'dine_in', 'delivery'])
            ->whereNotNull('completed_at')
            ->update(['handed_over_at' => DB::raw('completed_at')]);
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('handed_over_at');
        });
    }
};
