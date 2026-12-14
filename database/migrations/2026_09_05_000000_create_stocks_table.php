<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Stock as its own table, one row per BATCH (req: mirror inventory-pos).
     *
     * On-hand used to be a single number on the item, which cannot answer the
     * questions a kitchen actually asks: what did THIS delivery cost, and what
     * is about to go off? A batch carries its own cost, expiry and selling
     * price, so a delivery received at a higher price does not silently
     * re-value what is already on the shelf, and stock is consumed
     * oldest-expiry-first.
     *
     * `inventory_items.on_hand_base` stays as a CACHED total — recipes,
     * availability checks, stock counts and the dashboard all read it — and
     * StockMovementService keeps it equal to the sum of these rows.
     */
    public function up(): void
    {
        Schema::create('stocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('inventory_item_id')->constrained('inventory_items')->cascadeOnDelete();

            // Which delivery this layer arrived on. Null is the "loose" layer:
            // stock that predates batch tracking, or was adjusted in by hand.
            $table->string('batch_number')->nullable();
            $table->date('expiry_date')->nullable();

            // Base units, like on_hand_base. May go negative the same way
            // on-hand can, so the two can never disagree.
            $table->decimal('quantity_base', 16, 4)->default(0);
            // Paisa per base unit, for THIS batch — not the item's average.
            $table->decimal('unit_cost', 14, 4)->default(0);
            // What this batch is sold at, when that is tracked per batch.
            $table->bigInteger('selling_price')->nullable();
            // quantity x unit_cost, in whole paisa.
            $table->bigInteger('total_cost')->default(0);

            // Drives FEFO: earliest expiry first, then whatever arrived first.
            $table->timestamp('received_at')->nullable();
            // The delivery (or other document) that created the layer.
            $table->string('source_type')->nullable();
            $table->string('source_id')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'inventory_item_id']);
            $table->index(['tenant_id', 'expiry_date']);
            $table->index(['tenant_id', 'received_at']);
        });

        // Which layer a movement drew on. Null when a single event spanned
        // several layers — the movement then carries their blended cost.
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->foreignId('stock_id')->nullable()->after('inventory_item_id')
                ->constrained('stocks')->nullOnDelete();
        });

        // Short-dated goods are ordered and received with a date on them.
        Schema::table('purchase_order_lines', function (Blueprint $table) {
            $table->date('expiry_date')->nullable()->after('quantity_base');
        });

        Schema::table('goods_receipt_lines', function (Blueprint $table) {
            // What actually turned up may be dated differently from what was
            // ordered, so the receipt carries its own date and wins.
            $table->date('expiry_date')->nullable()->after('quantity_base');
            $table->bigInteger('selling_price')->nullable()->after('unit_cost_base');
        });

        // Everything already on the shelf becomes one opening layer per item,
        // so the new table agrees with on_hand_base from the first request
        // rather than reporting an empty store.
        $items = DB::table('inventory_items')
            ->where('on_hand_base', '<>', 0)
            ->get(['id', 'tenant_id', 'on_hand_base', 'cost_per_base_unit']);

        foreach ($items as $item) {
            DB::table('stocks')->insert([
                'tenant_id' => $item->tenant_id,
                'branch_id' => null,
                'inventory_item_id' => $item->id,
                'batch_number' => null,
                'expiry_date' => null,
                'quantity_base' => $item->on_hand_base,
                'unit_cost' => $item->cost_per_base_unit,
                'selling_price' => null,
                'total_cost' => (int) round((float) $item->on_hand_base * (float) $item->cost_per_base_unit),
                'received_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('goods_receipt_lines', function (Blueprint $table) {
            $table->dropColumn(['expiry_date', 'selling_price']);
        });

        Schema::table('purchase_order_lines', function (Blueprint $table) {
            $table->dropColumn('expiry_date');
        });

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('stock_id');
        });

        Schema::dropIfExists('stocks');
    }
};
