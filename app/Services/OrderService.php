<?php

namespace App\Services;

use App\Models\Combo;
use App\Models\Modifier;
use App\Models\MenuItemVariant;
use App\Models\DeliveryZone;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\RegisterSession;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Builds and edits OPEN orders. Every line snapshots its name, unit price, tax
 * rate and food cost at add time so the bill is immune to later catalogue edits
 * (req: "Snapshot name, price, tax rate and cost onto every order line").
 *
 * Tax is NOT computed here — it is finalised at payment (see CheckoutService).
 */
class OrderService
{
    /** Marks a discount as set by a price rule, not by a manager. */
    public const DISCOUNT_RULE = 'rule';

    public function __construct(
        protected RecipeCostService $costs,
        protected OrderNumberService $numbers,
        protected PricingService $pricing,
        protected BillCalculator $bills,
        protected CommissionService $commissions,
        protected LoyaltyService $loyalty,
    ) {
    }

    /**
     * The pricing context for this order, computed once per syncItems() call so
     * every line in one cart edit is judged against the same instant.
     */
    protected ?array $pricingContextCache = null;

    protected function pricingContext(Order $order): array
    {
        return $this->pricingContextCache ??= $this->pricing->context($order);
    }

    /** Open a new (empty) order. */
    public function open(array $attrs): Order
    {
        return $this->numbers->locked(OrderNumberService::ORDER, fn () => DB::transaction(function () use ($attrs) {
            return Order::create([
                'order_number' => $this->numbers->nextOrderNumber(),
                'branch_id' => $attrs['branch_id'] ?? null,
                'order_type' => $attrs['order_type'] ?? Order::TYPE_DINE_IN,
                'status' => Order::STATUS_OPEN,
                'table_label' => $attrs['table_label'] ?? null,
                'customer_name' => $attrs['customer_name'] ?? null,
                'customer_phone' => $attrs['customer_phone'] ?? null,
                'cashier_id' => $attrs['cashier_id'] ?? null,
                'register_session_id' => $attrs['register_session_id'] ?? null,
                // Table service (Phase 7): set when the order is taken at a
                // seated table, so the floor plan, the bill and the waiter
                // reports all see it. Null for takeaway/delivery.
                'dining_table_id' => $attrs['dining_table_id'] ?? null,
                'table_session_id' => $attrs['table_session_id'] ?? null,
                'waiter_id' => $attrs['waiter_id'] ?? null,
                // Customers & delivery (Phase 9).
                'customer_id' => $attrs['customer_id'] ?? null,
                'customer_address_id' => $attrs['customer_address_id'] ?? null,
                'delivery_zone_id' => $attrs['delivery_zone_id'] ?? null,
                // Aggregator ingestion (Phase 11).
                'aggregator_id' => $attrs['aggregator_id'] ?? null,
                'external_reference' => $attrs['external_reference'] ?? null,
                'notes' => $attrs['notes'] ?? null,
            ]);
        }));
    }

    /**
     * Cashiers may only work with orders they opened. Users with the
     * all-history permission (managers/admins) retain cross-cashier access.
     */
    public function assertCanAccess(Order $order, User $user): void
    {
        abort_unless(
            $this->visibleTo(Order::whereKey($order->getKey()), $user)->exists(),
            403,
            'You may only access your own orders.',
        );
    }

    /**
     * The orders a user may see without the "every cashier's sales" ability:
     * the ones they took, the ones paid into their drawer, and — while they
     * hold an open drawer — open orders nobody has taken payment for yet (a
     * waiter's orders, waiting for a cashier to settle them).
     *
     * @param  \Illuminate\Database\Eloquent\Builder<Order>  $query
     * @return \Illuminate\Database\Eloquent\Builder<Order>
     */
    public function visibleTo($query, User $user)
    {
        if ($user->can('pos.history-all.view')) {
            return $query;
        }

        $holdsDrawer = RegisterSession::where('cashier_id', $user->id)
            ->where('status', RegisterSession::STATUS_OPEN)
            ->exists();

        return $query->where(fn ($q) => $q
            ->where('cashier_id', $user->id)
            ->orWhereHas('registerSession', fn ($s) => $s->where('cashier_id', $user->id))
            ->when($holdsDrawer, fn ($q) => $q->orWhere(fn ($open) => $open
                ->where('status', Order::STATUS_OPEN)
                ->whereNull('register_session_id'))));
    }

    /**
     * What the ride costs the customer: the flat fee of the delivery zone.
     * The zone picked at the till wins; failing that, the zone of the saved
     * address. Nothing for any other kind of order.
     */
    public function deliveryFeeFor(Order $order): int
    {
        return max(0, (int) ($this->zoneFor($order)?->delivery_fee ?? 0));
    }

    public function zoneFor(Order $order): ?DeliveryZone
    {
        if ($order->order_type !== Order::TYPE_DELIVERY) {
            return null;
        }

        $order->loadMissing(['deliveryZone', 'customerAddress.zone']);

        return $order->deliveryZone ?? $order->customerAddress?->zone;
    }

    /**
     * Replace an open order's active (non-voided) lines with `$lines`. Voided
     * lines are audit records and are always kept.
     *
     * @param  array<int, array<string, mixed>>  $lines
     */
    /**
     * Replace the order's PENDING lines with $lines. Lines already fired to the
     * kitchen are left untouched: they are being cooked, so they are immutable
     * and are never re-sent. $lines therefore describes only the not-yet-fired
     * part of the cart — the client keeps fired lines as read-only rows.
     */
    public function syncItems(Order $order, array $lines): Order
    {
        $this->assertEditable($order);

        // Fresh context per cart edit: rules are re-evaluated as the clock
        // moves, but every line within one edit sees the same instant.
        $this->pricingContextCache = null;

        return DB::transaction(function () use ($order, $lines) {
            $pending = $order->items()
                ->where('is_voided', false)
                ->whereNull('fired_at')
                ->get();

            // A combo component is priced by its share of the fixed deal price,
            // which only ComboService can work out. The till has to send those
            // lines back on every cart sync, so remember what each one was
            // allocated BEFORE the pending lines are dropped and re-apply it on
            // the way back in. Without this the line is re-priced à la carte and
            // a Rs 1,000 deal quietly costs whatever its parts cost.
            //
            // The price comes from this snapshot and never from the request, so
            // echoing a combo line back cannot be used to set an arbitrary price.
            $comboPrices = $pending
                ->filter(fn (OrderItem $i) => $i->combo_line_key !== null)
                ->mapWithKeys(fn (OrderItem $i) => [
                    $this->comboPriceKey($i->combo_line_key, $i->variant_id) => [
                        'price' => (int) $i->unit_price,
                        // The deal's name is part of the line too — it is what
                        // tells the kitchen and the receipt that this pizza is
                        // half of a deal rather than an à-la-carte sale.
                        'name' => $i->name,
                    ],
                ])
                ->all();

            $pending->each->delete();

            foreach ($lines as $line) {
                $this->createLine($order, $this->restoreComboPrice($line, $comboPrices));
            }

            return $this->recalculate($order->refresh());
        });
    }

    /** Identifies one component within one sold combo. */
    protected function comboPriceKey(?string $lineKey, ?int $variantId): string
    {
        return $lineKey.'|'.$variantId;
    }

    /**
     * Re-apply the share this combo component was allocated when the deal was
     * added, replacing whatever price the request carried.
     *
     * @param  array<string, mixed>  $line
     * @param  array<string, int>  $comboPrices
     * @return array<string, mixed>
     */
    protected function restoreComboPrice(array $line, array $comboPrices): array
    {
        // A line that already carries a price was built HERE — by ComboService
        // when the deal was added, or by the controller re-sending a pending
        // line. Only the till's echo needs restoring, and it never carries one:
        // `unit_price_override` is not in the update() validation rules, so the
        // request cannot smuggle a price in.
        if (empty($line['combo_line_key']) || array_key_exists('unit_price_override', $line)) {
            return $line;
        }

        $key = $this->comboPriceKey($line['combo_line_key'], $line['variant_id'] ?? null);

        if (array_key_exists($key, $comboPrices)) {
            $line['unit_price_override'] = $comboPrices[$key]['price'];
            $line['name_override'] = $comboPrices[$key]['name'];
        } else {
            // The deal this line claims to belong to is not on the order, so
            // there is no share to restore. Price it like anything else.
            unset($line['unit_price_override'], $line['combo_id'], $line['combo_line_key']);
        }

        return $line;
    }

    /** Build a single order line with all snapshots and its children. */
    protected function createLine(Order $order, array $line): OrderItem
    {
        $quantity = max(1, (int) ($line['quantity'] ?? 1));
        $lineDiscount = max(0, (int) ($line['line_discount'] ?? 0));
        $halves = $line['halves'] ?? [];
        $isHalf = is_array($halves) && count($halves) >= 2;

        $basePrice = 0;
        $baseCost = 0;
        $taxRate = 0.0;
        $taxInclusive = false;
        $name = $line['name'] ?? 'Item';
        $primaryVariantId = null;
        $menuItemId = null;
        $halfRows = [];
        // Phase 8: which rule set this price, and where the discount came from.
        $priceRuleId = null;
        $discountSource = $lineDiscount > 0 ? 'manual' : null;
        $listPrice = null;

        if ($isHalf) {
            $labels = [];
            foreach ($halves as $i => $half) {
                $variant = $this->findVariant((int) ($half['variant_id'] ?? 0));
                $multiplier = (float) ($half['multiplier'] ?? 0.5);
                $price = $variant->price->paisa;
                $cost = $this->costs->costForVariant($variant);
                $basePrice += (int) round($price * $multiplier);
                $baseCost += (int) round($cost * $multiplier);
                $labels[] = '½ '.$this->variantLabel($variant);
                if ($i === 0) {
                    $menuItemId = $variant->menu_item_id;
                    $primaryVariantId = $variant->id;
                    [$taxRate, $taxInclusive] = $this->taxFor($variant);
                }
                $halfRows[] = [
                    'tenant_id' => $order->tenant_id,
                    'variant_id' => $variant->id,
                    'name' => $this->variantLabel($variant),
                    'multiplier' => $multiplier,
                    'price' => $price,
                    'unit_cost' => $cost,
                    'sort_order' => $i,
                ];
            }
            $name = implode(' / ', $labels);
            $listPrice = $basePrice;
        } else {
            $variant = $this->findVariant(
                (int) ($line['variant_id'] ?? 0),
                ! empty($line['combo_id']) ? (int) $line['combo_id'] : null,
            );
            $basePrice = $variant->price->paisa;
            $baseCost = $this->costs->costForVariant($variant);
            [$taxRate, $taxInclusive] = $this->taxFor($variant);

            // A deal with a tax of its own is taxed as one deal: every part
            // of it at the combo's rate, whatever its items carry à la carte.
            if (! empty($line['combo_id']) && ($comboTax = Combo::with('tax')->find($line['combo_id'])?->tax)) {
                [$taxRate, $taxInclusive] = [(float) $comboTax->rate, (bool) $comboTax->is_inclusive];
            }

            $name = $this->variantLabel($variant);
            $primaryVariantId = $variant->id;
            $menuItemId = $variant->menu_item_id;

            // Phase 8: a combo component is priced by its share of the fixed
            // combo price, so à-la-carte rules must not touch it. Everything
            // else is offered to the price rules, and whatever they decide is
            // SNAPSHOTTED here — the price is locked at line-add.
            $listPrice = $basePrice;

            if (array_key_exists('unit_price_override', $line)) {
                $basePrice = max(0, (int) $line['unit_price_override']);
            } else {
                [$ruled, $rule] = $this->pricing->priceForVariant($variant, $this->pricingContext($order));

                if ($rule !== null && $ruled < $basePrice) {
                    $basePrice = $ruled;
                    $priceRuleId = $rule->id;
                    $discountSource = 'rule';
                }
            }

            if (! empty($line['name_prefix'])) {
                $name = $line['name_prefix'].' · '.$name;
            }

            // A combo component re-sent by the till carries the name it was
            // given when the deal was added, so "2 Person Deal · …" survives a
            // cart sync instead of collapsing back to a bare item name.
            if (! empty($line['name_override'])) {
                $name = $line['name_override'];
            }
        }

        // Modifiers (snapshotted).
        //
        // An add-on's quantity is PER DISH: cheese on a line of two burgers
        // is two cheeses, and "double cheese" (quantity 2) is two on each.
        // That is what the kitchen ticket tells the cook, so it is what the
        // guest pays for; the line total multiplies it by the dish quantity.
        $modifierRows = [];
        $modifierTotal = 0;
        $modifierCostTotal = 0;
        foreach (($line['modifiers'] ?? []) as $mod) {
            $modifierId = (int) (is_array($mod) ? ($mod['modifier_id'] ?? 0) : $mod);
            $modQty = max(1, (int) (is_array($mod) ? ($mod['quantity'] ?? 1) : 1));
            $modifier = $this->findModifier($modifierId);
            $delta = $modifier->price_delta->paisa;
            $cost = $this->costs->costForRecipe($modifier->recipe);
            $modifierTotal += $delta * $modQty;
            $modifierCostTotal += $cost * $modQty;
            $modifierRows[] = [
                'tenant_id' => $order->tenant_id,
                'modifier_id' => $modifier->id,
                'modifier_group_id' => $modifier->modifier_group_id,
                'name' => $modifier->name,
                'price_delta' => $delta,
                'unit_cost' => $cost,
                'quantity' => $modQty,
            ];
        }

        // Dish and add-ons scale together with the line quantity.
        if ($lineDiscount > ($basePrice + $modifierTotal) * $quantity) {
            throw ValidationException::withMessages([
                'items' => "The discount on {$name} is more than the line is worth.",
            ]);
        }
        $lineTotal = max(0, ($basePrice + $modifierTotal) * $quantity - $lineDiscount);
        // unit_cost is the DISH's own cost per unit. Add-on cost lives on each
        // modifier row (its own unit_cost x its per-dish quantity).
        $unitCost = $baseCost;

        /** @var OrderItem $item */
        $item = $order->items()->create([
            'tenant_id' => $order->tenant_id,
            'menu_item_id' => $menuItemId,
            'variant_id' => $primaryVariantId,
            'name' => $name,
            'unit_price' => $basePrice,
            'list_unit_price' => $listPrice,
            'tax_rate' => $taxRate,
            'tax_inclusive' => $taxInclusive,
            'unit_cost' => $unitCost,
            'quantity' => $quantity,
            'line_discount' => $lineDiscount,
            'line_total' => $lineTotal,
            'is_half_and_half' => $isHalf,
            'notes' => $line['notes'] ?? null,
            'price_rule_id' => $priceRuleId,
            'discount_source' => $discountSource,
            'combo_id' => $line['combo_id'] ?? null,
            'combo_line_key' => $line['combo_line_key'] ?? null,
        ]);

        foreach ($modifierRows as $row) {
            $item->modifiers()->create($row);
        }
        foreach ($halfRows as $row) {
            $item->halves()->create($row);
        }

        return $item;
    }

    /** Void a single line. Requires an approval recorded by the caller. */
    public function voidItem(OrderItem $item, string $reason): OrderItem
    {
        $this->assertEditable($item->order);

        $item->update([
            'is_voided' => true,
            'void_reason' => $reason,
            'voided_at' => now(),
        ]);

        $this->recalculate($item->order->refresh());

        return $item;
    }

    /**
     * Void the whole order. Requires an approval recorded by the caller.
     * Delivery cancellation may also void a completed order after its posted
     * accounting entry has been reversed by the caller.
     */
    public function voidOrder(Order $order, string $reason, bool $allowPaid = false): Order
    {
        if ($allowPaid) {
            if (! in_array($order->status, [Order::STATUS_OPEN, Order::STATUS_COMPLETED], true)) {
                throw ValidationException::withMessages(['order' => 'This order is already voided or cannot be cancelled.']);
            }
        } else {
            $this->assertOpen($order);
            if ($order->payments()->exists()) {
                throw ValidationException::withMessages([
                    'order' => 'Part of this bill has already been paid — settle the rest instead of voiding it.',
                ]);
            }
        }

        $order->update([
            'status' => Order::STATUS_VOIDED,
            'void_reason' => $reason,
            'voided_at' => now(),
        ]);

        // A voided sale earns nobody anything. Pending commission for it is
        // withdrawn; anything already paid on a payslip is left alone.
        $this->commissions->cancelFor($order);
        $this->loyalty->reverseForOrder($order, auth()->id());

        return $order;
    }

    /** Override a line's unit price. Requires an approval. */
    public function overrideLinePrice(OrderItem $item, int $newUnitPrice): OrderItem
    {
        $this->assertEditable($item->order);

        // Add-ons are per dish, so they scale with the line quantity (see createLine).
        $modifierTotal = (int) $item->modifiers()->sum(DB::raw('price_delta * quantity'));
        $lineTotal = max(0, (max(0, $newUnitPrice) + $modifierTotal) * (int) $item->quantity - (int) $item->line_discount);

        $item->update([
            'unit_price' => max(0, $newUnitPrice),
            'line_total' => $lineTotal,
        ]);

        $this->recalculate($item->order->refresh());

        return $item;
    }

    /** Apply an order-level manual discount. Requires an approval. */
    /**
     * Put a manual discount on the bill, or take it off (a value of 0).
     *
     * What is stored is what the cashier TYPED — the type and the figure — not
     * just the rupees it came to, so recalculate() works it out again every
     * time the bill changes. Storing only the rupee amount froze a percentage
     * at whatever the subtotal was when it was applied.
     *
     * The reason is optional: the till applies a discount as it is typed, with
     * no prompt. It is still recorded against the cashier by the caller.
     */
    public function applyDiscount(Order $order, string $type, int $value, ?string $reason = null): Order
    {
        $this->assertEditable($order);

        if ($value <= 0) {
            $order->update([
                'discount_type' => null,
                'discount_value' => null,
                'discount_reason' => null,
                'discount_total' => 0,
            ]);

            return $this->recalculate($order->refresh());
        }

        // Refused, not quietly capped: a discount bigger than the bill would
        // give the whole order away with nothing on the screen to say so.
        if ($type === 'percent' && $value > 100) {
            throw ValidationException::withMessages(['value' => 'A percentage discount cannot be more than 100.']);
        }

        if ($type !== 'percent') {
            $subtotal = (int) $this->recalculate($order->refresh())->subtotal;
            if ($value > $subtotal) {
                throw ValidationException::withMessages([
                    'value' => 'The discount cannot be more than the order subtotal (Rs '.number_format($subtotal / 100, 2).').',
                ]);
            }
        }

        $order->update([
            'discount_type' => $type,
            'discount_value' => $value,
            'discount_reason' => $reason ?: 'Discount at the till',
        ]);

        return $this->recalculate($order->refresh());
    }

    /**
     * The manual part of the discount, worked out from what was typed against
     * the subtotal as it stands now.
     */
    protected function manualDiscountFor(Order $order, int $subtotal): int
    {
        $value = (int) ($order->discount_value ?? 0);

        if ($value <= 0) {
            // A discount applied before discount_value existed carries only its
            // rupee figure — keep honouring it rather than dropping it.
            return min($subtotal, max(0, (int) $order->discount_total));
        }

        return $order->discount_type === 'percent'
            ? (int) round($subtotal * min(100, $value) / 100)
            : min($subtotal, $value);
    }

    /**
     * Recompute the order's money from its active lines — including tax and
     * rounding, so the figure on the till is the figure the guest pays.
     *
     * Tax used to be left at zero here and only added at payment, which meant a
     * restaurant with an EXCLUSIVE tax saw one total on screen and had their
     * payment rejected against a larger one. BillCalculator is now the single
     * source for both.
     *
     * Order-scope price rules ("10% off the bill", "Rs 200 off over Rs 2,000")
     * are re-evaluated here rather than snapshotted, because they depend on the
     * subtotal and so must follow the cart as lines come and go. A manual,
     * manager-approved discount ADDS to whatever the rules already gave — it
     * never replaces the automatic discount, so a guest who gets both sees
     * both on the bill.
     */
    public function recalculate(Order $order): Order
    {
        if (! $order->isOpen()) {
            return $order;
        }

        $order->unsetRelation('customerAddress');
        $order->unsetRelation('deliveryZone');
        $items = $order->activeItems()->get();
        $subtotal = (int) $items->sum('line_total');
        $order->subtotal = $subtotal;
        [$ruleDiscount, $rule] = $this->pricing->orderDiscount($order);

        if ($this->hasManualDiscount($order)) {
            // Worked out afresh from what was typed. This used to add the rule
            // discount to the STORED total — which already held last time's
            // rule discount — so the two compounded on every recalculation.
            $discount = min($this->manualDiscountFor($order, $subtotal) + $ruleDiscount, $subtotal);
            $reason = $order->discount_reason;
            $type = $order->discount_type;
            $ruleId = $rule?->id;
        } else {
            $discount = $ruleDiscount;
            $type = $rule ? self::DISCOUNT_RULE : null;
            $reason = $rule?->name;
            $ruleId = $rule?->id;
        }

        $totals = $this->bills->totals($items, $discount, $this->deliveryFeeFor($order));

        $order->update([
            'delivery_fee' => $totals['delivery_fee'],
            'subtotal' => $totals['subtotal'],
            'discount_type' => $type,
            'discount_reason' => $reason,
            'discount_total' => $totals['discount'],
            'price_rule_id' => $ruleId,
            'tax_total' => $totals['tax_total'],
            'rounding_adjustment' => $totals['rounding'],
            'total' => $totals['total'],
        ]);

        return $order;
    }

    /**
     * Was this order's discount put there by a person? Anything the price rules
     * set is re-derived on every recalculation; a manual discount is not.
     */
    protected function hasManualDiscount(Order $order): bool
    {
        return $order->discount_type !== null && $order->discount_type !== self::DISCOUNT_RULE;
    }

    /**
     * The variant a line sells, if it can be sold.
     *
     * An item switched OFF in the menu (is_active) is hidden from the till's
     * grid, but it can still be sold as a part of a deal that offers it: a
     * drink that only comes in deals should not need its own tile. Switching
     * it off used to refuse every one of those deals with "This item is not
     * available." Marked unavailable (sold out) still refuses, deal or not.
     */
    protected function findVariant(int $id, ?int $comboId = null): MenuItemVariant
    {
        $variant = MenuItemVariant::with(['menuItem.tax', 'recipe.lines.inventoryItem'])->find($id);
        if (! $variant) {
            throw ValidationException::withMessages(['variant_id' => "Menu item variant {$id} not found."]);
        }

        $offeredByDeal = $comboId !== null
            && \App\Models\ComboSlotOption::query()
                ->where('menu_item_variant_id', $variant->id)
                ->whereHas('slot', fn ($q) => $q->where('combo_id', $comboId))
                ->exists();

        if (! $variant->is_active
            || ! $variant->menuItem
            || (! $variant->menuItem->is_active && ! $offeredByDeal)
            || ! $variant->menuItem->is_available) {
            throw ValidationException::withMessages(['variant_id' => 'This item is not available.']);
        }

        return $variant;
    }

    protected function findModifier(int $id): Modifier
    {
        $modifier = Modifier::with('recipe.lines.inventoryItem')->find($id);
        if (! $modifier) {
            throw ValidationException::withMessages(['modifier_id' => "Modifier {$id} not found."]);
        }

        return $modifier;
    }

    /** @return array{0: float, 1: bool} [rate, inclusive] */
    protected function taxFor(MenuItemVariant $variant): array
    {
        $tax = $variant->menuItem?->tax;

        return [$tax ? (float) $tax->rate : 0.0, $tax ? (bool) $tax->is_inclusive : false];
    }

    /** menu_item_id => how many active variants it has, for this request. */
    protected array $activeVariantCounts = [];

    /**
     * The name printed on the order line, the kitchen slip and the receipt.
     *
     * The size only goes in brackets when there is a size to choose. A product
     * sold one way prints as just its name — "Zinger Burger", not "Zinger
     * Burger (Zinger Burger)" or "Zinger Burger (Regular)".
     */
    protected function variantLabel(MenuItemVariant $variant): string
    {
        $item = $variant->menuItem?->name ?? 'Item';
        $size = trim((string) $variant->name);

        $onlyVariant = $variant->menu_item_id !== null
            && ($this->activeVariantCounts[$variant->menu_item_id] ??= MenuItemVariant::query()
                ->where('menu_item_id', $variant->menu_item_id)
                ->where('is_active', true)
                ->count()) <= 1;

        $saysNothing = $size === ''
            || strcasecmp($size, 'regular') === 0
            || strcasecmp($size, trim($item)) === 0;

        return $onlyVariant || $saysNothing ? $item : "{$item} ({$size})";
    }
    protected function assertEditable(Order $order): void
    {
        $this->assertOpen($order);

        if ($order->payments()->exists()) {
            throw ValidationException::withMessages([
                'order' => 'Part of this bill has already been paid — it can no longer be changed.',
            ]);
        }
    }

    protected function assertOpen(Order $order): void
    {
        if (! $order->isOpen()) {
            throw ValidationException::withMessages([
                'order' => 'This order is no longer open.',
            ]);
        }
    }

    /**
     * Lines still waiting to go to the kitchen. Firing sends exactly these and
     * stamps them, so a later edit can add a new round without disturbing food
     * that is already being cooked.
     */
    public function pendingItems(Order $order)
    {
        return $order->items()
            ->where('is_voided', false)
            ->whereNull('fired_at')
            ->with(['modifiers', 'halves'])
            ->get();
    }
}