<?php

namespace App\Http\Controllers\Api\V1\Reports;

use App\Http\Controllers\Controller;
use App\Models\Approval;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\User;
use App\Services\BusinessDayService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Sales reports used by the Sales tab. All report queries start from
 * tenant-scoped models and only completed orders count as sales.
 */
class SalesReportController extends Controller
{
    public function __construct(protected BusinessDayService $businessDays)
    {
    }

    /** @return array{0: string, 1: string} inclusive [from, to] datetimes */
    protected function range(Request $request): array
    {
        $user = $request->user();
        $branchId = $request->attributes->get('branch_id');
        $today = $this->businessDays->nowFor($user->tenant_id, $branchId)->toDateString();
        $from = $request->query('from') ?: '2000-01-01';
        $to = $request->query('to') ?: $today;

        return $this->businessDays->utcRangeFor($user->tenant_id, $branchId, $from, $to);
    }

    /** Common completed-order query for the sales report family. */
    protected function completedOrders(Request $request)
    {
        [$from, $to] = $this->range($request);

        return Order::query()
            ->where('status', Order::STATUS_COMPLETED)
            ->whereBetween('completed_at', [$from, $to]);
    }

    /** Overview: one row per completed business day. */
    public function overview(Request $request): JsonResponse
    {
        $user = $request->user();
        $orders = $this->completedOrders($request)->get([
            'branch_id', 'completed_at', 'subtotal', 'discount_total', 'tax_total', 'delivery_fee', 'rounding_adjustment', 'total',
        ]);

        $rows = $orders
            ->groupBy(fn (Order $order) => $this->businessDays
                ->businessDateFor($user->tenant_id, $order->branch_id, $order->completed_at)
                ->toDateString())
            ->map(function ($dayOrders, string $day) {
                $gross = (int) $dayOrders->sum('subtotal');
                $discount = (int) $dayOrders->sum('discount_total');
                $total = (int) $dayOrders->sum('total');
                $fees = (int) $dayOrders->sum('delivery_fee');
                $rounding = (int) $dayOrders->sum('rounding_adjustment');
                // The columns add up: net + tax added + delivery fee + rounding
                // = total. Tax already inside prices is reported apart.
                $taxAdded = $total - ($gross - $discount) - $fees - $rounding;

                return [
                    'day' => $day,
                    'orders' => $dayOrders->count(),
                    'gross_sales' => $gross,
                    'discount' => $discount,
                'net_sales' => $gross - $discount,
                'tax' => $taxAdded,
                'tax_included' => max(0, (int) $dayOrders->sum('tax_total') - $taxAdded),
                'delivery_fees' => $fees,
                'rounding' => $rounding,
                'total' => $total,
                'average_order' => $dayOrders->count() ? (int) round(($gross - $discount) / $dayOrders->count()) : 0,
            ];
            })
            ->sortBy('day')
            ->values();

        return response()->json([
            'data' => $rows,
            'meta' => ['totals' => [
                'orders' => (int) $rows->sum('orders'),
                'gross_sales' => (int) $rows->sum('gross_sales'),
                'discount' => (int) $rows->sum('discount'),
                'net_sales' => (int) $rows->sum('net_sales'),
                'tax' => (int) $rows->sum('tax'),
                'tax_included' => (int) $rows->sum('tax_included'),
                'delivery_fees' => (int) $rows->sum('delivery_fees'),
                'rounding' => (int) $rows->sum('rounding'),
                'total' => (int) $rows->sum('total'),
            ]],
        ]);
    }

    /** Sales grouped by the menu item snapshot on each order line. */
    public function salesByMenuItem(Request $request): JsonResponse
    {
        $rows = $this->itemSalesQuery($request)
            ->selectRaw('order_items.menu_item_id, order_items.name as menu_item, COALESCE(categories.name, \'Uncategorised\') as category, SUM(order_items.quantity) as quantity_sold, SUM(order_items.line_total + order_items.line_discount) as gross_sales, ROUND(SUM(order_items.line_discount + (CASE WHEN orders.subtotal > 0 THEN orders.discount_total * order_items.line_total / orders.subtotal ELSE 0 END))) as discount, ROUND(SUM(order_items.line_total - (CASE WHEN orders.subtotal > 0 THEN orders.discount_total * order_items.line_total / orders.subtotal ELSE 0 END))) as net_sales, SUM(order_items.unit_cost * order_items.quantity) as food_cost')
            ->groupBy('order_items.menu_item_id', 'order_items.name', 'categories.name')
            ->orderByDesc('net_sales')
            ->get()
            ->map(fn ($row) => $this->itemRow($row, true))
            ->values();

        return response()->json(['data' => $rows]);
    }

    /** Sales grouped by menu category. */
    public function salesByCategory(Request $request): JsonResponse
    {
        $rows = $this->itemSalesQuery($request)
            ->selectRaw('COALESCE(categories.id, 0) as category_id, COALESCE(categories.name, \'Uncategorised\') as category, COUNT(DISTINCT order_items.menu_item_id) as menu_items, SUM(order_items.quantity) as quantity_sold, SUM(order_items.line_total + order_items.line_discount) as gross_sales, ROUND(SUM(order_items.line_discount + (CASE WHEN orders.subtotal > 0 THEN orders.discount_total * order_items.line_total / orders.subtotal ELSE 0 END))) as discount, ROUND(SUM(order_items.line_total - (CASE WHEN orders.subtotal > 0 THEN orders.discount_total * order_items.line_total / orders.subtotal ELSE 0 END))) as net_sales, SUM(order_items.unit_cost * order_items.quantity) as food_cost')
            ->groupBy('categories.id', 'categories.name')
            ->orderByDesc('net_sales')
            ->get()
            ->map(fn ($row) => [
                'category_id' => (int) $row->category_id,
                'category' => $row->category,
                'menu_items' => (int) $row->menu_items,
                'quantity_sold' => (int) $row->quantity_sold,
                'gross_sales' => (int) $row->gross_sales,
                'discount' => (int) $row->discount,
                'net_sales' => (int) $row->net_sales,
                'food_cost' => (int) $row->food_cost,
                'profit' => (int) $row->net_sales - (int) $row->food_cost,
            ])
            ->values();

        return response()->json(['data' => $rows]);
    }

    /** Sales grouped by the customer attached to the order. */
    public function salesByCustomer(Request $request): JsonResponse
    {
        $rows = $this->completedOrders($request)
            ->leftJoin('customers', function ($join) {
                $join->on('customers.id', '=', 'orders.customer_id')
                    ->on('customers.tenant_id', '=', 'orders.tenant_id');
            })
            ->selectRaw("COALESCE(customers.id, 0) as customer_id, COALESCE(customers.name, NULLIF(orders.customer_name, ''), 'Walk-in') as customer, COALESCE(customers.phone, orders.customer_phone) as phone, COUNT(*) as transactions, SUM(orders.total) as total_sales, AVG(orders.total) as average_order")
            ->groupBy('customers.id', 'customers.name', 'customers.phone', 'orders.customer_name', 'orders.customer_phone')
            ->orderByDesc('total_sales')
            ->get()
            ->map(fn ($row) => [
                'customer_id' => (int) $row->customer_id,
                'customer' => $row->customer,
                'phone' => $row->phone,
                'transactions' => (int) $row->transactions,
                'total_sales' => (int) $row->total_sales,
                'average_order' => (int) round($row->average_order ?? 0),
            ])
            ->values();

        return response()->json(['data' => $rows]);
    }

    /** Sales grouped by ordering channel (dine-in, takeaway, delivery, etc.). */
    public function salesByChannel(Request $request): JsonResponse
    {
        $rows = $this->completedOrders($request)
            ->selectRaw('order_type as channel_code, COUNT(*) as orders, SUM(total) as total_sales, AVG(total) as average_order')
            ->groupBy('order_type')
            ->orderByDesc('total_sales')
            ->get()
            ->map(fn ($row) => [
                'channel_code' => $row->channel_code,
                'channel' => $this->channelLabel($row->channel_code),
                'orders' => (int) $row->orders,
                'total_sales' => (int) $row->total_sales,
                'average_order' => (int) round($row->average_order ?? 0),
            ])
            ->values();

        return response()->json(['data' => $rows]);
    }

    public function dailySales(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);

        $rows = Order::where('status', Order::STATUS_COMPLETED)
            ->whereBetween('completed_at', [$from, $to])
            ->selectRaw('DATE(completed_at) as day, COUNT(*) as orders, SUM(subtotal) as subtotal, SUM(discount_total) as discount, SUM(tax_total) as tax, SUM(total) as total')
            ->groupBy('day')
            ->orderBy('day')
            ->get();

        return response()->json([
            'data' => $rows->map(fn ($r) => [
                'day' => $r->day,
                'orders' => (int) $r->orders,
                'subtotal' => (int) $r->subtotal,
                'discount' => (int) $r->discount,
                'tax' => (int) $r->tax,
                'total' => (int) $r->total,
            ]),
        ]);
    }

    public function salesByPaymentMethod(Request $request): JsonResponse
    {
        $orderIds = $this->completedOrders($request)->select('orders.id');

        $rows = Payment::query()
            ->join('orders', function ($join) {
                $join->on('orders.id', '=', 'payments.order_id')
                    ->on('orders.tenant_id', '=', 'payments.tenant_id');
            })
            ->leftJoin('payment_methods', function ($join) {
                $join->on('payment_methods.id', '=', 'payments.payment_method_id')
                    ->on('payment_methods.tenant_id', '=', 'payments.tenant_id');
            })
            ->whereIn('payments.order_id', $orderIds)
            ->selectRaw("payments.payment_method_id, COALESCE(payment_methods.name, 'Unknown') as method, COUNT(*) as payments, SUM(payments.amount) as amount, SUM(payments.tax_attributed) as tax, AVG(payments.amount) as average_payment")
            ->groupBy('payments.payment_method_id', 'payment_methods.name')
            ->orderByDesc('amount')
            ->get()
            ->map(fn ($row) => [
                'payment_method_id' => $row->payment_method_id,
                'method' => $row->method,
                'payments' => (int) $row->payments,
                'count' => (int) $row->payments,
                'amount' => (int) $row->amount,
                'tax' => (int) $row->tax,
                'average_payment' => (int) round($row->average_payment ?? 0),
            ])
            ->values();

        return response()->json(['data' => $rows]);
    }

    /** Join completed order lines to their current category where available. */
    protected function itemSalesQuery(Request $request)
    {
        $orderIds = $this->completedOrders($request)->select('orders.id');

        return OrderItem::query()
            ->join('orders', function ($join) {
                $join->on('orders.id', '=', 'order_items.order_id')
                    ->on('orders.tenant_id', '=', 'order_items.tenant_id');
            })
            ->leftJoin('menu_items', function ($join) {
                $join->on('menu_items.id', '=', 'order_items.menu_item_id')
                    ->on('menu_items.tenant_id', '=', 'order_items.tenant_id');
            })
            ->leftJoin('categories', function ($join) {
                $join->on('categories.id', '=', 'menu_items.category_id')
                    ->on('categories.tenant_id', '=', 'order_items.tenant_id');
            })
            ->whereIn('order_items.order_id', $orderIds)
            ->where('order_items.is_voided', false)
            ->whereBetween('orders.completed_at', $this->range($request));
    }

    protected function itemRow(object $row, bool $includeCategory = false): array
    {
        $result = [
            'menu_item_id' => $row->menu_item_id,
            'menu_item' => $row->menu_item,
            'quantity_sold' => (int) $row->quantity_sold,
            'gross_sales' => (int) $row->gross_sales,
            'discount' => (int) $row->discount,
            'net_sales' => (int) $row->net_sales,
            'food_cost' => (int) $row->food_cost,
            'profit' => (int) $row->net_sales - (int) $row->food_cost,
        ];

        if ($includeCategory) {
            $result['category'] = $row->category;
        }

        return $result;
    }

    protected function channelLabel(?string $channel): string
    {
        return [
            'dine_in' => 'Dine in',
            'takeaway' => 'Takeaway',
            'delivery' => 'Delivery',
            'self_order' => 'Self order',
            'aggregator' => 'Aggregator',
        ][$channel] ?? str($channel ?: 'Unknown')->replace('_', ' ')->title()->toString();
    }

    public function voidsByCashier(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);

        $rows = Approval::whereIn('action', [Approval::ACTION_VOID_LINE, Approval::ACTION_VOID_ORDER])
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('requested_by, action, COUNT(*) as count')
            ->groupBy('requested_by', 'action')
            ->get();

        $names = User::pluck('name', 'id');

        return response()->json([
            'data' => $rows->map(fn ($r) => [
                'cashier_id' => $r->requested_by,
                'cashier' => $names[$r->requested_by] ?? 'Unknown',
                'action' => $r->action,
                'count' => (int) $r->count,
            ]),
        ]);
    }

    public function discountsByCashier(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);

        $rows = Order::where('status', Order::STATUS_COMPLETED)
            ->where('discount_total', '>', 0)
            ->whereBetween('completed_at', [$from, $to])
            ->selectRaw('cashier_id, COUNT(*) as orders, SUM(discount_total) as discount')
            ->groupBy('cashier_id')
            ->get();

        $names = User::pluck('name', 'id');

        return response()->json([
            'data' => $rows->map(fn ($r) => [
                'cashier_id' => $r->cashier_id,
                'cashier' => $names[$r->cashier_id] ?? 'Unknown',
                'orders' => (int) $r->orders,
                'discount' => (int) $r->discount,
            ]),
        ]);
    }
}