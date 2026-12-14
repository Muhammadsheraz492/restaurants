<?php

namespace App\Listeners;

use App\Events\OrderCompleted;
use App\Models\InventoryItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Recipe;
use App\Models\StockMovement;
use App\Services\StockMovementService;
use App\Support\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Deducts ingredient stock for a completed order by walking each sold line
 * through its recipe — the variant, each half at its multiplier, and every
 * modifier — writing one signed `sale` movement per recipe line.
 *
 * A DIRECT inventory link (one inventory item chosen on the menu item's
 * create/edit page) is a FALLBACK, never a double count: it only deducts
 * when the sold line has no recipe to walk. Where both exist, the recipe is
 * authoritative and the link is ignored. Combos have no link of their own —
 * a deal is built from menu items, and each component carries its own.
 *
 * Runs INLINE when the sale is taken (not on the queue): the restaurant runs
 * on machines where no queue worker is guaranteed to be up, and a sale whose
 * stock never left the shelf is worse than a sale that waits a few
 * milliseconds for the deduction. It is idempotent — an orders.stock_deducted_at
 * flag (set inside the same transaction as the movements) means a retry after
 * a failure re-runs cleanly and never double-counts.
 *
 * A queued job has no authenticated request, so it uses TenantContext::runAs to
 * establish the tenant context for the duration — that makes the tenant global
 * scope constrain relationship loads AND makes tenant_id auto-stamping work.
 */
class DeductStockForOrder
{
    public function __construct(
        protected StockMovementService $stock,
        protected TenantContext $tenant,
    ) {
    }

    public function handle(OrderCompleted $event): void
    {
        try {
            $this->tenant->runAs($event->tenantId, function () use ($event) {
                $order = Order::with([
                    'activeItems.variant.recipe.lines.inventoryItem',
                    'activeItems.modifiers.modifier.recipe.lines.inventoryItem',
                    'activeItems.halves.variant.recipe.lines.inventoryItem',
                    'activeItems.menuItem.linkedInventoryItem',
                ])->find($event->orderId);

                if (! $order || $order->stock_deducted_at !== null) {
                    return; // gone, or already deducted — never double-count
                }

                DB::transaction(function () use ($order) {
                    $alreadyDeducted = Order::whereKey($order->getKey())
                        ->lockForUpdate()
                        ->value('stock_deducted_at');

                    if ($alreadyDeducted !== null) {
                        return;
                    }

                    foreach ($order->activeItems as $item) {
                        $qty = (float) $item->quantity;

                        // THE RECIPE IS AUTHORITATIVE. A sold line walks its
                        // recipe first — the variant (or each half at its
                        // multiplier) — and a DIRECT link only fills the gap
                        // when there is no recipe. Deducting both would count
                        // the same sale twice.
                        $recipeDeducted = false;

                        if ($item->is_half_and_half && $item->halves->isNotEmpty()) {
                            foreach ($item->halves as $half) {
                                $recipeDeducted = $this->deduct($half->variant?->recipe, $qty * (float) $half->multiplier, $order, $item,
                                ) || $recipeDeducted;
                            }
                        } else {
                            $recipeDeducted = $this->deduct($item->variant?->recipe, $qty, $order, $item);
                        }

                        // Modifiers carry their own recipe (extra cheese; or a
                        // negative line for "no onion" cancelling the base usage).
                        // The modifier quantity is per dish, so the line uses
                        // it once for every dish on it.
                        foreach ($item->modifiers as $mod) {
                            $this->deduct($mod->modifier?->recipe, (float) $mod->lineQuantity($item), $order, $item);
                        }

                        if ($recipeDeducted) {
                            continue; // the recipe covered this sale — the link is ignored
                        }

                        // No recipe: the DIRECT link takes over. A MENU ITEM
                        // linked to one inventory item takes that item straight
                        // off the shelf, one unit per unit sold — whether the
                        // line is à-la-carte or a component inside a deal.
                        if ($item->menuItem?->linkedInventoryItem) {
                            $this->deductLinked($item->menuItem->linkedInventoryItem, $qty, $order, $item);
                        }
                    }

                    $order->forceFill(['stock_deducted_at' => now()])->save();
                });
            });
        } catch (\Throwable $e) {
            // The sale is already committed and paid by the time this runs. A
            // deduction failure must never turn a taken payment into an error
            // on the till — it is logged instead, and because the idempotency
            // flag was not set the deduction can simply be re-run for the
            // order (the same way a failed queue job used to be retried).
            Log::error('Stock deduction failed for completed order', [
                'order_id' => $event->orderId,
                'tenant_id' => $event->tenantId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Deduct every line of one recipe, scaled by $multiplier (qty × portion).
     *
     * @return bool whether a movement was actually written — lets the caller
     *              know the recipe covered the sale (so a direct link is not
     *              also applied)
     */
    protected function deduct(?Recipe $recipe, float $multiplier, Order $order, OrderItem $item): bool
    {
        if (! $recipe || $multiplier == 0.0) {
            return false;
        }

        $deducted = false;

        foreach ($recipe->lines as $line) {
            $inventoryItem = $line->inventoryItem;
            if (! $inventoryItem) {
                continue;
            }

            // Per portion, inflated by the line's waste %, then scaled to quantity.
            $perPortion = (float) $line->quantity_base * (1 + ((float) $line->waste_pct / 100));
            $quantityBase = $perPortion * $multiplier;
            if ($quantityBase == 0.0) {
                continue;
            }

            $this->deductLinked($inventoryItem, $quantityBase, $order, $item);
            $deducted = true;
        }

        return $deducted;
    }

    /**
     * Write one `sale` movement for a directly-linked inventory item.
     */
    protected function deductLinked(InventoryItem $inventoryItem, float $quantityBase, Order $order, OrderItem $item): void
    {
        if ($quantityBase == 0.0) {
            return;
        }

        $this->stock->record($inventoryItem, StockMovement::TYPE_SALE, -$quantityBase, [
            'branch_id' => $order->branch_id,
            'source' => $order,
            'created_by' => $order->cashier_id,
            'reason_code' => 'sale',
            // The movements ledger shows this and its search box finds it,
            // so a sale row reads as "Order 1021" instead of a nameless line.
            'reason' => 'Order '.$order->order_number,
            // The order's journal entry is written ONCE by CheckoutService
            // with all of the bill's rows (cash, tab, COGS together). These
            // movements post nothing on their own — a per-ingredient entry
            // per order was the "many entries for one bill" the books
            // should not show. CheckoutService stamps the one reference
            // onto them afterwards.
            'post_to_ledger' => false,
        ]);
    }
}