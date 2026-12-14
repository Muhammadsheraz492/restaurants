<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Two things the inventory screens could not say before.
     *
     * `reorder_level_base` is the quantity below which an item counts as
     * running low — without it "Low stock" is a card that can never light up,
     * and a stock list can only tell you what has already run out.
     *
     * `journal_reference` ties a stock movement to the posting it produced.
     * Stock that leaves without being sold — wastage, breakage, a staff meal —
     * is a real cost, and this is the thread from the ledger row back to the
     * journal entry that recorded it.
     */
    public function up(): void
    {
        Schema::table('inventory_items', function (Blueprint $table) {
            // In BASE units, like on_hand_base. 0 means "never warn".
            $table->decimal('reorder_level_base', 16, 4)->default(0)->after('on_hand_base');
        });

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->string('journal_reference')->nullable()->after('business_date')->index();
        });

        // A count posts ONE entry covering every line, so the reference lives
        // on the document rather than on each correction it wrote.
        Schema::table('stock_counts', function (Blueprint $table) {
            $table->string('journal_reference')->nullable()->after('posted_by');
        });
    }

    public function down(): void
    {
        Schema::table('stock_counts', function (Blueprint $table) {
            $table->dropColumn('journal_reference');
        });

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropIndex(['journal_reference']);
            $table->dropColumn('journal_reference');
        });

        Schema::table('inventory_items', function (Blueprint $table) {
            $table->dropColumn('reorder_level_base');
        });
    }
};
