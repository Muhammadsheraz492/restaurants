<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Append-only stock ledger. Every change to on-hand stock — a sale
        // deducting through a recipe, a goods receipt, wastage, a transfer, a
        // manual adjustment, or a stock-count correction — is one signed row
        // here. Rows are never edited or deleted; on_hand_base on inventory_items
        // is a denormalised running total kept in lockstep by StockMovementService.
        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('inventory_item_id')->constrained('inventory_items')->cascadeOnDelete();
            // purchase | sale | wastage | transfer | adjustment | count_correction
            $table->string('type')->index();
            // Signed base-unit quantity: + increases on-hand, - decreases it.
            $table->decimal('quantity_base', 16, 4);
            // Cost snapshot at movement time, paisa per base unit (fractional
            // allowed, mirrors inventory_items.cost_per_base_unit).
            $table->decimal('unit_cost', 14, 4)->default(0);
            // Signed extended value in whole paisa = round(quantity_base * unit_cost).
            $table->bigInteger('value')->default(0);
            // What caused it: an Order (uuid id), GoodsReceipt / Wastage / StockCount
            // (bigint ids), or null for a manual adjustment. A string id holds both.
            $table->string('source_type')->nullable();
            $table->string('source_id')->nullable();
            $table->string('reason_code')->nullable();
            $table->string('reason')->nullable();
            $table->date('business_date')->nullable()->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // Denormalised running on-hand quantity in base units. The stock_movements
        // ledger is the source of truth; this column is the fast read for lists,
        // valuation and recipe-availability checks.
        Schema::table('inventory_items', function (Blueprint $table) {
            $table->decimal('on_hand_base', 16, 4)->default(0)->after('cost_per_base_unit');
        });

        // Set once the order-completed listener has deducted stock, so a queued
        // retry can never double-deduct (idempotency guard).
        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('stock_deducted_at')->nullable()->after('completed_at');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('stock_deducted_at');
        });
        Schema::table('inventory_items', function (Blueprint $table) {
            $table->dropColumn('on_hand_base');
        });
        Schema::dropIfExists('stock_movements');
    }
};
