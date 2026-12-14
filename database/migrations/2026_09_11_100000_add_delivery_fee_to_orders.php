<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A delivery order charges the customer the zone's delivery fee on top of
     * the food. It is snapshotted on the order (paisa), so a later change to
     * the zone's fee never rewrites a bill already sent out.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->bigInteger('delivery_fee')->default(0)->after('rounding_adjustment');
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->bigInteger('delivery_fee')->default(0)->after('rounding_adjustment');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('delivery_fee');
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn('delivery_fee');
        });
    }
};
