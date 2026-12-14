<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderSplit;
use App\Models\OrderSplitItem;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Splitting one bill into several (req Phase 7): by item, or evenly across N
 * people. Even shares go through Money::allocate() so the paisa always add back
 * up to the order total — nobody pays a rounding error, and no rupee vanishes.
 *
 * Splits are a BILLING view of an open order: they never change the order's
 * lines or totals, and re-splitting simply replaces the previous plan.
 */
class OrderSplitService
{
    public function __construct(protected BillCalculator $bills)
    {
    }

    /**
     * Divide the order evenly between $people.
     *
     * @return \Illuminate\Support\Collection<int, OrderSplit>
     */
    public function splitEvenly(Order $order, int $people): \Illuminate\Support\Collection
    {
        $this->assertSplittable($order);

        if ($people < 2) {
            throw new RuntimeException('An even split needs at least two people.');
        }

        $shares = Money::fromPaisa($this->payableTotal($order))->allocateEvenly($people);

        return DB::transaction(function () use ($order, $shares) {
            $this->clear($order);

            $splits = collect();
            foreach ($shares as $i => $share) {
                $splits->push(OrderSplit::create([
                    'order_id' => $order->id,
                    'sequence' => $i + 1,
                    'method' => OrderSplit::METHOD_EVENLY,
                    'label' => 'Guest '.($i + 1),
                    'amount' => $share instanceof Money ? $share->paisa : (int) $share,
                    'status' => OrderSplit::STATUS_UNPAID,
                ]));
            }

            return $splits;
        });
    }

    /**
     * Split by item: each group is a list of order_item ids forming one bill.
     * Every active line must appear in exactly one group, so the shares add up
     * to the whole bill and nothing is silently left unpaid.
     *
     * @param  list<array{label?:string|null, order_item_ids:list<int>}>  $groups
     * @return \Illuminate\Support\Collection<int, OrderSplit>
     */
    public function splitByItem(Order $order, array $groups): \Illuminate\Support\Collection
    {
        $this->assertSplittable($order);

        if (count($groups) < 2) {
            throw new RuntimeException('A split needs at least two bills.');
        }

        $lines = $order->activeItems()->get()->keyBy('id');
        $assigned = [];

        foreach ($groups as $group) {
            foreach ($group['order_item_ids'] ?? [] as $id) {
                if (! $lines->has($id)) {
                    throw new RuntimeException("Line #{$id} is not on this order.");
                }
                if (isset($assigned[$id])) {
                    throw new RuntimeException("Line #{$id} was put on more than one bill.");
                }
                $assigned[$id] = true;
            }
        }

        $missing = $lines->keys()->reject(fn ($id) => isset($assigned[$id]));
        if ($missing->isNotEmpty()) {
            throw new RuntimeException('Every item must be on a bill — '.$missing->count().' left over.');
        }

        return DB::transaction(function () use ($order, $groups, $lines) {
            $this->clear($order);

            // What each group's lines cost after their share of the discount
            // plus their own exclusive tax, so a guest pays the tax on what
            // THEY ordered. The whole payable bill (delivery fee and rounding
            // included) is then shared in those proportions via allocate(),
            // so the bills always add up to exactly what is owed.
            $dues = $this->bills->lineDues($lines->values(), (int) $order->discount_total);

            $groupDues = [];
            foreach ($groups as $i => $group) {
                $groupDues[$i] = collect($group['order_item_ids'] ?? [])->sum(fn ($id) => (int) ($dues[$id] ?? 0));
            }

            $payable = $this->payableTotal($order);
            $amounts = array_sum($groupDues) > 0
                ? Money::fromPaisa($payable)->allocate($groupDues)
                : Money::fromPaisa($payable)->allocateEvenly(count($groups));

            $splits = collect();
            foreach ($groups as $i => $group) {
                $split = OrderSplit::create([
                    'order_id' => $order->id,
                    'sequence' => $i + 1,
                    'method' => OrderSplit::METHOD_BY_ITEM,
                    'label' => $group['label'] ?? 'Bill '.($i + 1),
                    'amount' => $amounts[$i]->paisa,
                    'status' => OrderSplit::STATUS_UNPAID,
                ]);

                foreach ($group['order_item_ids'] ?? [] as $id) {
                    OrderSplitItem::create([
                        'order_split_id' => $split->id,
                        'order_item_id' => $id,
                        'amount' => (int) $lines[$id]->line_total,
                    ]);
                }

                $splits->push($split);
            }

            return $splits;
        });
    }

   public function markPaid(OrderSplit $split, int $amount): OrderSplit
    {
        if ($amount <= 0) {
            throw new RuntimeException('That bill is already settled.');
        }

        $paid = (int) $split->amount_paid + $amount;

        $split->update([
            'amount_paid' => $paid,
            'status' => $paid >= (int) $split->amount ? OrderSplit::STATUS_PAID : OrderSplit::STATUS_UNPAID,
            'paid_at' => $paid >= (int) $split->amount ? now() : null,
        ]);

        return $split->fresh();
    }

    /** Drop the current split plan (re-splitting, or going back to one bill). */
    public function clear(Order $order): void
    {
        $order->splits()->each(function (OrderSplit $split) {
            if ((int) $split->amount_paid > 0) {
                throw new RuntimeException('A bill in this split has already been paid — it cannot be re-split.');
            }
            $split->delete();
        });
    }

    public function payableTotal(Order $order): int
    {
        $total = $this->bills->forOrder($order)['total'];

        return max(0, $total - (int) $order->payments()->sum('amount'));
    }

    protected function assertSplittable(Order $order): void
    {
        if (! $order->isOpen()) {
            throw new RuntimeException('Only an open order can be split.');
        }

        if ($order->activeItems()->count() === 0) {
            throw new RuntimeException('There is nothing on this order to split.');
        }
    }
}