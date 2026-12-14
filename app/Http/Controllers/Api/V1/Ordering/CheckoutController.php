<?php

namespace App\Http\Controllers\Api\V1\Ordering;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\V1\Ordering\OrderController;
use App\Models\Order;
use App\Services\CheckoutService;
use App\Services\KitchenTicketService;
use App\Services\CustomerService;
use App\Services\DeliveryService;
use App\Services\FiscalService;
use App\Services\LoyaltyService;
use App\Services\OrderService;
use App\Services\PrintingService;
use App\Services\PosSettingsService;
use App\Services\RegisterSessionService;
use App\Services\TableService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CheckoutController extends Controller
{
    public function __construct(
        protected CheckoutService $checkout,
        protected PrintingService $printing,
        protected KitchenTicketService $kitchen,
        protected TableService $tables,
        protected LoyaltyService $loyalty,
        protected CustomerService $customers,
        protected DeliveryService $deliveries,
        protected FiscalService $fiscal,
        protected OrderService $orders,
        protected PosSettingsService $pos,
    ) {}

    /** Take payment, finalise tax, create the invoice, and queue the receipt. */
    public function pay(Request $request, Order $order): JsonResponse
    {
        $this->orders->assertCanAccess($order, $request->user());
        $tenantId = $request->user()->tenant_id;
        $data = $request->validate([
            'payments' => ['required', 'array', 'min:1'],
            'payments.*.payment_method_id' => ['required', 'integer', Rule::exists('payment_methods', 'id')->where('tenant_id', $tenantId)],
            'payments.*.amount' => ['required', 'integer', 'min:1'],
            'payments.*.tendered' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'payments.*.change' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'payments.*.reference' => ['sometimes', 'nullable', 'string', 'max:255'],
            'kitchen_dispatch' => ['sometimes', 'in:print,board,both'],
            'print' => ['sometimes', 'boolean'],
        ]);

        // Payment first: a refused payment must leave no trace, so the order
        // only goes to the kitchen once the money has been taken.
        app(RegisterSessionService::class)->takePaymentInto($order, $request->user());
        $order = $this->checkout->pay($order, $data['payments'], $request->user()->id);
        $dispatch = $data['kitchen_dispatch']
            ?? $this->pos->forTenant($tenantId, $request->attributes->get('branch_id'))['kitchen_dispatch'];

        $this->kitchen->fire(
            $order,
            $request->user()->id,
            broadcast: $dispatch !== 'print'
                && app(\App\Services\FeatureService::class)->allows($request->attributes->get('tenant'), 'kitchen'),
        );

        $receipt = $this->afterSale($order, $data['print'] ?? true);

        return response()->json([
            'data' => app(OrderController::class)->show($request, $order)->getData()->data,
            'receipt' => $receipt,
        ]);
    }

    public function afterSale(Order $order, bool $print = true): ?array
    {
        // A settled bill turns the table "billed" on the plan; the waiter still
        // has to close the visit, which is what frees the table.
        $this->tables->refreshStatus($order->diningTable);

        // Phase 9: a named customer earns points and has their history rolled
        // forward. Both are idempotent, so a retry never double-counts.
        if ($order->customer) {
            $this->loyalty->earn($order, $order->customer);
            $this->customers->recordOrder($order->customer, $order);
        }

        // A delivery order gets its run created so it appears on the board.
        if ($order->order_type === Order::TYPE_DELIVERY) {
            $delivery = $this->deliveries->createFor($order);
            $delivery->update(['cod_amount' => $this->deliveries->cashToCollect($order)]);
            $order->unsetRelation('delivery');
        }

        // Phase 11: record the intent to fiscalise and queue the submission.
        // Deliberately AFTER payment and never awaited — the sale completes and
        // prints even when the authority is unreachable.
        $this->fiscal->queueFor($order);

        // Hand the receipt back for the TILL'S BROWSER to print. The server is
        // on a VPS and cannot reach a printer on the restaurant's LAN, so the
        // paper comes out of whatever printer that PC has installed, via
        // Chrome's print dialog. Sending it with the payment response means the
        // cashier never waits on a second request to print.
        return $print ? $this->printing->receiptDirectives($order) : null;
    }
}
