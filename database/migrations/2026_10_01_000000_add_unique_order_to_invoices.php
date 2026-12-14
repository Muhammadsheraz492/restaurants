<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One order, one invoice. CheckoutService now locks the order while it is
 * paid; this makes the database refuse a second invoice even if some other
 * path ever skips that lock.
 *
 * Existing duplicates are NOT removed automatically — they are financial
 * records with payments and journal entries behind them. The migration stops
 * and names them so they can be reviewed and cleaned up by hand first.
 */
return new class extends Migration
{
    public function up(): void
    {
        $duplicates = DB::table('invoices')
            ->select('order_id', DB::raw('COUNT(*) as n'))
            ->groupBy('order_id')
            ->having('n', '>', 1)
            ->pluck('n', 'order_id');

        if ($duplicates->isNotEmpty()) {
            throw new RuntimeException(
                'Cannot add unique invoices.order_id: these orders have more than one invoice — '
                .$duplicates->map(fn ($n, $order) => "{$order} ({$n})")->implode(', ')
                .'. Review and remove the duplicate invoices, payments and journal entries, then migrate again.'
            );
        }

        Schema::table('invoices', function (Blueprint $table) {
            $table->unique('order_id');
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropUnique(['order_id']);
        });
    }
};
