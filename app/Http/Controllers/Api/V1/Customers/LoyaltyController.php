<?php

namespace App\Http\Controllers\Api\V1\Customers;

use App\Services\BusinessDayService;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\LoyaltyTransaction;
use App\Models\Order;
use App\Services\LoyaltyService;
use App\Services\OrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Loyalty points (req Phase 9). Redemption lands on the order as a DISCOUNT
 * whose source is recorded as `loyalty`, so the Phase 8 discount-by-source
 * report separates it from rule and manual discounts without any extra work.
 */
class LoyaltyController extends Controller
{
    public function __construct(
        protected LoyaltyService $loyalty,
        protected OrderService $orders,
    ) {
    }

    /** Balance + ledger for one customer. */
    public function show(Customer $customer): JsonResponse
    {
        $account = $this->loyalty->accountFor($customer);

        return response()->json([
            'data' => [
                'customer_id' => $customer->id,
                'points' => (int) $account->points_balance,
                'lifetime_points' => (int) $account->lifetime_points,
                'value' => $account->valueInPaisa(),
                'transactions' => $account->transactions()
                    ->latest('id')
                    ->limit(100)
                    ->get()
                    ->map(fn (LoyaltyTransaction $t) => [
                        'id' => $t->id,
                        'type' => $t->type,
                        'points' => (int) $t->points,
                        'value' => (int) $t->value,
                        'note' => $t->note,
                        'expires_at' => optional($t->expires_at)->toDateString(),
                        'created_at' => BusinessDayService::localTime($t->created_at),
                    ])->all(),
            ],
            'meta' => [
                'point_value_paisa' => (int) config('loyalty.point_value_paisa', 100),
                'min_redeem_points' => (int) config('loyalty.min_redeem_points', 50),
                'earn_per_paisa' => (int) config('loyalty.earn_per_paisa', 10000),
            ],
        ]);
    }

    /**
     * Redeem points against an open order. The points move, and the resulting
     * value is applied to the order as a loyalty-sourced discount.
     */
    public function redeem(Request $request, Customer $customer): JsonResponse
    {
        $data = $request->validate([
            'points' => ['required', 'integer', 'min:1'],
            'order_id' => ['required', Rule::exists('orders', 'id')->where('tenant_id', $request->user()->tenant_id)],
        ]);

        $order = Order::findOrFail($data['order_id']);
        abort_unless($order->isOpen(), 422, 'Only an open order can have points redeemed against it.');

        try {
            [$points, $value] = $this->loyalty->redeem($customer, (int) $data['points'], $order, $request->user()->id);
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        // Stack the redemption on top of any discount already on the bill.
        $order->update([
            'discount_total' => (int) $order->discount_total + $value,
            'discount_type' => 'amount',
            'discount_reason' => "Loyalty: {$points} points",
        ]);
        $this->orders->recalculate($order->refresh());

        return response()->json([
            'data' => [
                'points_redeemed' => $points,
                'value' => $value,
                'points_remaining' => (int) $this->loyalty->accountFor($customer)->points_balance,
                'order_total' => (int) $order->fresh()->total,
            ],
        ]);
    }

    /** Manual correction by a manager. */
    public function adjust(Request $request, Customer $customer): JsonResponse
    {
        $data = $request->validate([
            'points' => ['required', 'integer'],
            'note' => ['required', 'string', 'max:255'],
        ]);

        try {
            $this->loyalty->adjust($customer, (int) $data['points'], $data['note'], $request->user()->id);
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['data' => ['points' => (int) $this->loyalty->accountFor($customer)->points_balance]]);
    }
}
