<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderItem;
use App\Support\Money;
use Illuminate\Support\Collection;

/**
 * The one place a bill's tax, rounding and grand total are worked out.
 *
 * This exists because the till and the payment endpoint used to compute the
 * total SEPARATELY: `OrderService::recalculate()` set `total = subtotal −
 * discount` and left tax for later, while `CheckoutService::pay()` added
 * exclusive tax on top. The moment a restaurant configured an exclusive tax the
 * two disagreed, the cashier was shown the smaller figure, and paying it was
 * rejected with "Payments (172800) must total the amount due (174500)".
 *
 * Tax is still SNAPSHOTTED per line at line-add (each order item carries the
 * rate and the inclusive flag it was sold under, per req Phase 3) — this only
 * decides what those snapshots add up to, and it now gives the same answer
 * whoever asks.
 */
class BillCalculator
{
    /**
     * @param  Collection<int, OrderItem>  $items  the order's active lines
     * @param  int  $discountTotal  the order-level discount, in paisa
     * @return array{
     *     subtotal: int, discount: int, net: int,
     *     tax_total: int, tax_inclusive: int, tax_exclusive: int,
     *     rounding: int, total: int
     * }
     */
    public function totals(Collection $items, int $discountTotal, int $deliveryFee = 0): array
    {
        $subtotal = (int) $items->sum('line_total');
        $discount = min(max(0, $discountTotal), $subtotal);

        // Spread the order-level discount across lines by their share of the
        // subtotal, so each line's taxable base reflects the discount.
        $lineTotals = $items->pluck('line_total')->map(fn ($v) => (int) $v)->all();
        $shares = $discount > 0
            ? Money::fromPaisa($discount)->allocate($lineTotals ?: [1])
            : array_fill(0, count($lineTotals), Money::zero());

        $inclusive = 0;   // already inside the price — reporting only
        $exclusive = 0;   // added on top — the guest pays this

        foreach ($items->values() as $i => $item) {
            $net = (int) $item->line_total - $shares[$i]->paisa;
            $rate = (float) $item->tax_rate;
            if ($rate <= 0 || $net <= 0) {
                continue;
            }

            if ($item->tax_inclusive) {
                // Tax is already inside the price: extract it rather than add it.
                $base = (int) round($net / (1 + $rate / 100));
                $inclusive += $net - $base;
            } else {
                $exclusive += (int) round($net * $rate / 100);
            }
        }

        $net = $subtotal - $discount;
        $deliveryFee = max(0, $deliveryFee);
        $grandPreRound = $net + $exclusive + $deliveryFee;
        $total = $this->round($grandPreRound);

        return [
            'subtotal' => $subtotal,
            'discount' => $discount,
            'net' => $net,
            'tax_total' => $inclusive + $exclusive,
            'tax_inclusive' => $inclusive,
            'tax_exclusive' => $exclusive,
            'delivery_fee' => $deliveryFee,
            'rounding' => $total - $grandPreRound,
            'total' => $total,
        ];
    }

    public function lineDues(Collection $items, int $discountTotal): array
    {
        $subtotal = (int) $items->sum('line_total');
        $discount = min(max(0, $discountTotal), $subtotal);

        $lineTotals = $items->pluck('line_total')->map(fn ($v) => (int) $v)->all();
        $shares = $discount > 0
            ? Money::fromPaisa($discount)->allocate($lineTotals ?: [1])
            : array_fill(0, count($lineTotals), Money::zero());

        $dues = [];
        foreach ($items->values() as $i => $item) {
            $net = (int) $item->line_total - $shares[$i]->paisa;
            $rate = (float) $item->tax_rate;
            $exclusive = ($rate > 0 && $net > 0 && ! $item->tax_inclusive)
                ? (int) round($net * $rate / 100)
                : 0;

            $dues[$item->id] = max(0, $net) + $exclusive;
        }

        return $dues;
    }

    /** Convenience: the totals for an order, from its own active lines. */
    public function forOrder(Order $order): array
    {
        return $this->totals($order->activeItems()->get(), (int) $order->discount_total, (int) $order->delivery_fee);
    }

    /** Cash rounding to the configured increment (100 = nearest rupee). */
    protected function round(int $value): int
    {
        $inc = (int) config('pos.rounding_increment', 0);
        if ($inc <= 0) {
            return $value;
        }

        return (int) (round($value / $inc) * $inc);
    }
}