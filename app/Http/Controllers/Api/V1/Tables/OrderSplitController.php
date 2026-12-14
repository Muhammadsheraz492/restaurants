<?php

namespace App\Http\Controllers\Api\V1\Tables;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderSplit;
use App\Http\Controllers\Api\V1\Ordering\CheckoutController;
use App\Services\CheckoutService;
use App\Services\OrderSplitService;
use App\Services\RegisterSessionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Split bills (req Phase 7): by item, or evenly across N people. Splits are a
 * billing view over an open order — they never alter its lines or totals.
 */
class OrderSplitController extends Controller
{
    public function __construct(protected OrderSplitService $splits)
    {
    }

    public function index(Order $order): JsonResponse
    {
        return response()->json(['data' => $this->payload($order)]);
    }

    /** Divide evenly between N guests. */
    public function evenly(Request $request, Order $order): JsonResponse
    {
        $data = $request->validate([
            'people' => ['required', 'integer', 'min:2', 'max:50'],
        ]);

        try {
            $this->splits->splitEvenly($order, $data['people']);
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['data' => $this->payload($order->fresh())], 201);
    }

    /** Split by item: each group of lines becomes its own bill. */
    public function byItem(Request $request, Order $order): JsonResponse
    {
        $data = $request->validate([
            'groups' => ['required', 'array', 'min:2'],
            'groups.*.label' => ['nullable', 'string', 'max:100'],
            'groups.*.order_item_ids' => ['required', 'array', 'min:1'],
            'groups.*.order_item_ids.*' => ['integer'],
        ]);

        try {
            $this->splits->splitByItem($order, $data['groups']);
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['data' => $this->payload($order->fresh())], 201);
    }

    /**
     * Settle one guest's share with real tenders. It goes through checkout
     * like any payment — drawer, tax share, and the sale's journal entry once
     * the last share is in — rather than being merely flagged as paid.
     */
    public function pay(Request $request, Order $order, OrderSplit $split, CheckoutService $checkout): JsonResponse
    {
        abort_unless((string) $split->order_id === (string) $order->id, 404);

        $tenantId = $request->user()->tenant_id;
        $data = $request->validate([
            'payments' => ['required', 'array', 'min:1'],
            'payments.*.payment_method_id' => ['required', 'integer', Rule::exists('payment_methods', 'id')->where('tenant_id', $tenantId)],
            'payments.*.amount' => ['required', 'integer', 'min:1'],
            'payments.*.tendered' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'payments.*.reference' => ['sometimes', 'nullable', 'string', 'max:255'],
            'print' => ['sometimes', 'boolean'],
        ]);

        app(RegisterSessionService::class)->takePaymentInto($order, $request->user());
        $order = $checkout->paySplit($order, $split, $data['payments'], $request->user()->id);

        $receipt = $order->status === Order::STATUS_COMPLETED
            ? app(CheckoutController::class)->afterSale($order, $data['print'] ?? true)
            : null;

        return response()->json([
            'data' => $this->payload($order->fresh()),
            'receipt' => $receipt,
        ]);
    }

    /** Drop the split plan and go back to a single bill. */
    public function destroy(Order $order): JsonResponse
    {
        try {
            $this->splits->clear($order);
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['message' => 'Split cleared.']);
    }

    protected function payload(Order $order): array
    {
        $splits = $order->splits()->with('items')->orderBy('sequence')->get();

        return [
            'order_id' => $order->id,
            'order_number' => (int) $order->order_number,
            'order_total' => (int) $order->total,
            'payable' => (int) $order->total,
            'amount_paid' => (int) $order->payments()->sum('amount'),
            'splits' => $splits->map(fn (OrderSplit $s) => [
                'id' => $s->id,
                'sequence' => (int) $s->sequence,
                'method' => $s->method,
                'label' => $s->label,
                'amount' => (int) $s->amount,
                'amount_paid' => (int) $s->amount_paid,
                'outstanding' => $s->outstanding(),
                'status' => $s->status,
                'order_item_ids' => $s->items->pluck('order_item_id')->all(),
            ])->all(),
            'meta' => [
                'allocated' => (int) $splits->sum('amount'),
                'paid' => (int) $splits->sum('amount_paid'),
            ],
        ];
    }
}