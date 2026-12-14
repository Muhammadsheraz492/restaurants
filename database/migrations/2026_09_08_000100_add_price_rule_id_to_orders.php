<?php

use App\Models\PriceRule;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Which whole-bill deal discounted an order.
 *
 * An order-scope rule ("10% off the bill") discounts the ORDER, not its lines,
 * so order_items.price_rule_id can never point at it — an order-scope rule has
 * no lines of its own. Until now the order carried only the rule's NAME in
 * discount_reason: enough for a receipt, but a dead end for the rule screens,
 * which list an order rule's usage by asking order_items for its id and so can
 * never find an order it priced. Names are also editable and repeatable, so a
 * string is no substitute for a key.
 *
 * Snapshotted like every other order-scope field: OrderService::recalculate()
 * writes it when a rule fires and clears it the moment the discount is no
 * longer a rule's. Older orders left only their discount_reason behind, so
 * they are backfilled by matching that name to an order-scope rule of the same
 * tenant — the closest link the historical data can give.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('price_rule_id')->nullable()->after('discount_reason')->constrained('price_rules')->nullOnDelete();
        });

        // Orders completed before this column existed recorded the rule's name
        // (discount_reason) but not its id. Names are not unique, so restrict
        // the match to order-scope rules of the SAME tenant.
        DB::table('orders')
            ->join('price_rules', function ($join) {
                $join->on('price_rules.name', '=', 'orders.discount_reason')
                    ->on('price_rules.tenant_id', '=', 'orders.tenant_id')
                    ->where('price_rules.scope', PriceRule::SCOPE_ORDER);
            })
            ->where('orders.discount_type', 'rule')
            ->whereNull('orders.price_rule_id')
            ->update(['orders.price_rule_id' => DB::raw('price_rules.id')]);
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignKey('price_rule_id');
            $table->dropColumn('price_rule_id');
        });
    }
};
