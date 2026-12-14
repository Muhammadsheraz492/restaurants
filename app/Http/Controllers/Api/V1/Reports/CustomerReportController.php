<?php

namespace App\Http\Controllers\Api\V1\Reports;

use App\Services\BusinessDayService;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\CustomerPayment;
use App\Models\CustomerTransaction;
use App\Models\Order;
use App\Services\CheckoutService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Customer account reports.
 *
 * Customer balances are integer paisa throughout the API. The report uses
 * customer_transactions as the source of truth for account movements and
 * only uses customers.current_balance as a fallback for legacy records that
 * have no ledger rows yet.
 */
class CustomerReportController extends Controller
{
    private const TABS = [
        'ledger', 'balance', 'aging', 'advance', 'payments', 'top_customers', 'orders',
    ];

    private const ORDER_TYPES = [
        Order::TYPE_DINE_IN => 'Dine-in',
        Order::TYPE_TAKEAWAY => 'Takeaway',
        Order::TYPE_DELIVERY => 'Delivery',
        Order::TYPE_SELF_ORDER => 'Self-order',
        Order::TYPE_AGGREGATOR => 'Aggregator',
    ];

    private const ORDER_STATUSES = [
        Order::STATUS_OPEN => 'Open',
        Order::STATUS_COMPLETED => 'Completed',
        Order::STATUS_VOIDED => 'Voided',
    ];

    public function index(Request $request): JsonResponse
    {
        $tab = in_array($request->query('tab', 'ledger'), self::TABS, true)
            ? (string) $request->query('tab', 'ledger')
            : 'ledger';
        $from = $this->date($request->query('from'), now()->startOfMonth());
        $to = $this->date($request->query('to'), now());

        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }

        // A ledger is a statement for one account. Returning every customer's
        // movements together makes the running balance ambiguous, so the API
        // deliberately waits for the customer selector.
        if ($tab === 'ledger' && ! $request->filled('customer_id')) {
            // A running ledger needs one customer, but its summary cards are
            // still useful before the selector is chosen. Aggregate the
            // filtered book and keep the ambiguous rows hidden.
            $result = $this->ledgerReport($request, $from, $to);
            $result['rows'] = collect();
            $result['requires_customer'] = true;
        } else {
            $result = match ($tab) {
                'ledger' => $this->ledgerReport($request, $from, $to),
                'balance' => $this->balanceReport($request),
                'aging' => $this->agingReport($request),
                'advance' => $this->advanceReport($request),
                'payments' => $this->paymentReport($request, $from, $to),
                'top_customers' => $this->topCustomersReport($request, $from, $to),
                'orders' => $this->orderReport($request, $from, $to),
            };
        }

        return response()->json([
            'data' => $result['rows'],
            'meta' => [
                'tab' => $tab,
                'from' => $from,
                'to' => $to,
                'kpis' => $result['kpis'],
                'options' => $this->options(),
                'requires_customer' => $result['requires_customer'] ?? false,
            ],
        ]);
    }

    protected function date(mixed $value, Carbon $fallback): string
    {
        if (! is_string($value) || trim($value) === '') {
            return $fallback->toDateString();
        }

        try {
            return Carbon::parse($value)->toDateString();
        } catch (\Throwable) {
            return $fallback->toDateString();
        }
    }

    /** @return Builder<Customer> */
    protected function customerQuery(Request $request, bool $search = true): Builder
    {
        $query = Customer::query();

        if ($customerId = $request->query('customer_id')) {
            $query->whereKey($customerId);
        }

        if ($group = trim((string) $request->query('customer_group'))) {
            $query->where('customer_group', $group);
        }

        if ($search && ($term = trim((string) $request->query('q')))) {
            $query->search($term);
        }

        return $query;
    }

    /** @return array<string, mixed> */
    protected function options(): array
    {
        return [
            'customers' => Customer::query()
                ->orderBy('name')
                ->get(['id', 'name', 'code', 'phone'])
                ->map(fn (Customer $customer) => [
                    'value' => $customer->id,
                    'label' => trim(($customer->code ? $customer->code.' · ' : '').($customer->name ?: 'Walk-in')),
                    'hint' => $customer->phone,
                ])->values(),
            'groups' => Customer::query()
                ->whereNotNull('customer_group')
                ->where('customer_group', '!=', '')
                ->distinct()
                ->orderBy('customer_group')
                ->pluck('customer_group')
                ->values(),
            'methods' => collect(CustomerPayment::METHODS)->map(fn (string $method) => [
                'value' => $method,
                'label' => $this->methodLabel($method),
            ])->values(),
            'order_types' => collect(self::ORDER_TYPES)->map(fn (string $label, string $value) => [
                'value' => $value,
                'label' => $label,
            ])->values(),
            'statuses' => collect(self::ORDER_STATUSES)->map(fn (string $label, string $value) => [
                'value' => $value,
                'label' => $label,
            ])->values(),
        ];
    }

    /** @return array{rows: Collection, kpis: array<string, mixed>} */
    protected function ledgerReport(Request $request, string $from, string $to): array
    {
        $base = CustomerTransaction::query()
            ->with([
                'customer:id,name,code,phone,customer_group',
                'order:id,order_number',
            ])
            ->whereDate('transaction_date', '<=', $to);

        if ($customerId = $request->query('customer_id')) {
            $base->where('customer_id', $customerId);
        }
        if ($group = trim((string) $request->query('customer_group'))) {
            $base->whereHas('customer', fn (Builder $query) => $query->where('customer_group', $group));
        }
        if ($term = trim((string) $request->query('q'))) {
            $like = "%{$term}%";
            $base->where(function (Builder $query) use ($like) {
                $query->where('reference', 'like', $like)
                    ->orWhere('note', 'like', $like)
                    ->orWhereHas('customer', fn (Builder $customer) => $customer
                        ->where('name', 'like', $like)
                        ->orWhere('code', 'like', $like)
                        ->orWhere('phone', 'like', $like));
            });
        }

        $openingByCustomer = (clone $base)
            ->whereDate('transaction_date', '<', $from)
            ->selectRaw("customer_id, COALESCE(SUM(CASE WHEN type = 'debit' THEN amount ELSE -amount END), 0) AS opening")
            ->groupBy('customer_id')
            ->pluck('opening', 'customer_id');

        $transactions = (clone $base)
            ->whereDate('transaction_date', '>=', $from)
            ->statementOrder()
            ->get();

        $running = $openingByCustomer->map(fn ($amount) => (int) $amount)->all();
        $adjustments = 0;
        $rows = $transactions->map(function (CustomerTransaction $transaction) use (&$running, &$adjustments): array {
            $customerId = $transaction->customer_id;
            $signed = $transaction->signedAmount();
            $running[$customerId] = (int) ($running[$customerId] ?? 0) + $signed;
            $event = (string) $transaction->event;
            $isDebit = $transaction->type === CustomerTransaction::TYPE_DEBIT;

            $sale = $event === CustomerTransaction::EVENT_SALE && $isDebit ? (int) $transaction->amount : 0;
            $return = $event === CustomerTransaction::EVENT_REFUND ? (int) $transaction->amount : 0;
            $recovery = in_array($event, [
                CustomerTransaction::EVENT_PAYMENT,
                CustomerTransaction::EVENT_WRITE_OFF,
            ], true) ? (int) $transaction->amount : 0;
            $adjustment = ! $sale && ! $return && ! $recovery ? $signed : 0;
            $adjustments += abs($adjustment);
            $reference = $transaction->order?->order_number ?: $transaction->reference;

            return [
                'id' => $transaction->id,
                'customer_id' => $customerId,
                'vch' => $reference ?: 'CT-'.$transaction->id,
                'date' => optional($transaction->transaction_date)->toDateString(),
                'customer_name' => $transaction->customer?->name ?: 'Walk-in',
                'customer_code' => $transaction->customer?->code,
                'particulars' => CustomerTransaction::events()[$event] ?? ucfirst(str_replace('_', ' ', $event)),
                'note' => $transaction->note,
                'sale' => $sale,
                'return' => $return,
                'recovery' => $recovery,
                'balance' => $running[$customerId],
                'dc' => $running[$customerId] < 0 ? 'Cr' : 'Dr',
            ];
        })->reverse()->values();

        return [
            'rows' => $rows,
            'kpis' => [
                'sales' => (int) $rows->sum('sale'),
                'returns' => (int) $rows->sum('return'),
                'recoveries' => (int) $rows->sum('recovery'),
                'adjustments' => $adjustments,
                // Include customers whose opening balance is carried into the
                // period even when they had no new transaction in the window.
                'closing' => (int) array_sum($running),
            ],
        ];
    }

    /** @return array{rows: Collection, kpis: array<string, mixed>} */
    protected function balanceReport(Request $request): array
    {
        $customers = $this->customerQuery($request)->orderBy('name')->get();
        $balances = $this->balances($customers);
        $rows = $customers->map(function (Customer $customer) use ($balances): array {
            $balance = $balances[$customer->id] ?? (int) $customer->current_balance;
            $limit = $customer->credit_limit === null ? null : (int) $customer->credit_limit;

            return [
                'id' => $customer->id,
                'customer_id' => $customer->id,
                'code' => $customer->code,
                'name' => $customer->name ?: 'Walk-in',
                'phone' => $customer->phone,
                'customer_group' => $customer->customer_group,
                'credit_limit' => $limit,
                'current_balance' => $balance,
                'available_credit' => $limit === null ? null : max(0, $limit - $balance),
                'status' => $balance > 0 ? 'owing' : ($balance < 0 ? 'advance' : 'clear'),
                'over_limit' => $limit !== null && $limit > 0 && $balance > $limit,
            ];
        })->values();

        return [
            'rows' => $rows,
            'kpis' => [
                'customers' => $rows->count(),
                'receivable' => (int) $rows->sum(fn (array $row) => max(0, (int) $row['current_balance'])),
                'advance' => (int) $rows->sum(fn (array $row) => max(0, -(int) $row['current_balance'])),
                'over_limit' => $rows->where('over_limit', true)->count(),
                'with_activity' => $rows->filter(fn (array $row) => (int) $row['current_balance'] !== 0)->count(),
            ],
        ];
    }

    /** @return array{rows: Collection, kpis: array<string, mixed>} */
    protected function agingReport(Request $request): array
    {
        $customers = $this->customerQuery($request)->orderBy('name')->get();
        $balances = $this->balances($customers);
        $transactions = CustomerTransaction::query()
            ->whereIn('customer_id', $customers->pluck('id'))
            ->where('type', CustomerTransaction::TYPE_DEBIT)
            ->orderByDesc('transaction_date')
            ->orderByDesc('id')
            ->get(['id', 'customer_id', 'amount', 'transaction_date']);
        $charges = $transactions->groupBy('customer_id');
        $today = Carbon::today();

        $rows = $customers->map(function (Customer $customer) use ($balances, $charges, $today): array {
            $outstanding = max(0, (int) ($balances[$customer->id] ?? $customer->current_balance));
            $buckets = [
                'current' => 0,
                'd1_30' => 0,
                'd31_60' => 0,
                'd61_90' => 0,
                'd90_plus' => 0,
            ];
            $remaining = $outstanding;
            $terms = (int) $customer->payment_terms_days;

            foreach ($charges->get($customer->id, collect()) as $charge) {
                if ($remaining <= 0) {
                    break;
                }

                $slice = min($remaining, (int) $charge->amount);
                $due = Carbon::parse($charge->transaction_date)->addDays($terms);
                $days = $due->isFuture() ? 0 : (int) $due->diffInDays($today);
                $bucket = match (true) {
                    $days <= 0 => 'current',
                    $days <= 30 => 'd1_30',
                    $days <= 60 => 'd31_60',
                    $days <= 90 => 'd61_90',
                    default => 'd90_plus',
                };
                $buckets[$bucket] += $slice;
                $remaining -= $slice;
            }

            if ($remaining > 0) {
                $buckets['d90_plus'] += $remaining;
            }

            return [
                'id' => $customer->id,
                'customer_id' => $customer->id,
                'code' => $customer->code,
                'name' => $customer->name ?: 'Walk-in',
                'phone' => $customer->phone,
                'bucket_current' => $buckets['current'],
                'bucket_1_30' => $buckets['d1_30'],
                'bucket_31_60' => $buckets['d31_60'],
                'bucket_61_90' => $buckets['d61_90'],
                'bucket_90_plus' => $buckets['d90_plus'],
                'total_outstanding' => $outstanding,
            ];
        })->filter(fn (array $row) => (int) $row['total_outstanding'] > 0)->values();

        return [
            'rows' => $rows,
            'kpis' => [
                'customers' => $rows->count(),
                'current' => (int) $rows->sum('bucket_current'),
                'd1_30' => (int) $rows->sum('bucket_1_30'),
                'd31_90' => (int) $rows->sum(fn (array $row) => $row['bucket_31_60'] + $row['bucket_61_90']),
                'd90_plus' => (int) $rows->sum('bucket_90_plus'),
            ],
        ];
    }

    /** @return array{rows: Collection, kpis: array<string, mixed>} */
    protected function advanceReport(Request $request): array
    {
        $customers = $this->customerQuery($request)->orderBy('name')->get();
        $balances = $this->balances($customers);
        $rows = $customers->map(function (Customer $customer) use ($balances): array {
            $balance = (int) ($balances[$customer->id] ?? $customer->current_balance);

            return [
                'id' => $customer->id,
                'customer_id' => $customer->id,
                'code' => $customer->code,
                'name' => $customer->name ?: 'Walk-in',
                'phone' => $customer->phone,
                'advance_amount' => max(0, -$balance),
                'notes' => $customer->notes,
            ];
        })->filter(fn (array $row) => $row['advance_amount'] > 0)->values();

        return [
            'rows' => $rows,
            'kpis' => [
                'customers' => $rows->count(),
                'advance' => (int) $rows->sum('advance_amount'),
                'largest' => (int) ($rows->max('advance_amount') ?: 0),
                'with_notes' => $rows->filter(fn (array $row) => filled($row['notes']))->count(),
                'average' => $rows->count() ? (int) round($rows->sum('advance_amount') / $rows->count()) : 0,
            ],
        ];
    }

    /** @return array{rows: Collection, kpis: array<string, mixed>} */
    protected function paymentReport(Request $request, string $from, string $to): array
    {
        $query = CustomerPayment::query()
            ->with('customer:id,name,code,phone,customer_group')
            ->whereDate('received_at', '>=', $from)
            ->whereDate('received_at', '<=', $to)
            ->orderByDesc('received_at')
            ->orderByDesc('id');

        if ($customerId = $request->query('customer_id')) {
            $query->where('customer_id', $customerId);
        }
        if ($group = trim((string) $request->query('customer_group'))) {
            $query->whereHas('customer', fn (Builder $customer) => $customer->where('customer_group', $group));
        }
        if ($method = trim((string) $request->query('method'))) {
            $query->where('method', $method);
        }
        if ($term = trim((string) $request->query('q'))) {
            $like = "%{$term}%";
            $query->where(function (Builder $payment) use ($like) {
                $payment->where('number', 'like', $like)
                    ->orWhere('reference', 'like', $like)
                    ->orWhere('notes', 'like', $like)
                    ->orWhereHas('customer', fn (Builder $customer) => $customer
                        ->where('name', 'like', $like)
                        ->orWhere('code', 'like', $like)
                        ->orWhere('phone', 'like', $like));
            });
        }

        $payments = $query->get();
        $rows = $payments->map(fn (CustomerPayment $payment): array => [
            'id' => $payment->id,
            'customer_id' => $payment->customer_id,
            'date' => optional($payment->received_at)->toDateString(),
            'customer_name' => $payment->customer?->name ?: 'Walk-in',
            'customer_code' => $payment->customer?->code,
            'label' => $this->methodLabel($payment->method),
            'method' => $payment->method,
            'reference' => $payment->number ?: $payment->reference,
            'note' => $payment->notes ?: $payment->reference,
            'amount' => (int) $payment->amount,
        ])->values();

        return [
            'rows' => $rows,
            'kpis' => [
                'receipts' => $rows->count(),
                'received' => (int) $rows->sum('amount'),
                'cash' => (int) $payments->where('method', CustomerPayment::METHOD_CASH)->sum('amount'),
                'bank_card' => (int) $payments->whereIn('method', [CustomerPayment::METHOD_BANK, CustomerPayment::METHOD_CARD])->sum('amount'),
                'other' => (int) $payments->whereIn('method', [CustomerPayment::METHOD_CHEQUE, CustomerPayment::METHOD_OTHER])->sum('amount'),
            ],
        ];
    }

    /** @return array{rows: Collection, kpis: array<string, mixed>} */
    protected function topCustomersReport(Request $request, string $from, string $to): array
    {
        $customers = $this->customerQuery($request)->get();
        $balances = $this->balances($customers);
        $ids = $customers->pluck('id');
        $orders = Order::query()
            ->where('status', Order::STATUS_COMPLETED)
            ->whereNotNull('customer_id')
            ->whereIn('customer_id', $ids)
            ->whereBetween('completed_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->with('payments:id,order_id,amount')
            ->get(['id', 'customer_id', 'total']);
        $byCustomer = $orders->groupBy('customer_id');

        $rows = $customers->map(function (Customer $customer) use ($byCustomer, $balances): ?array {
            $customerOrders = $byCustomer->get($customer->id, collect());
            if ($customerOrders->isEmpty()) {
                return null;
            }

            return [
                'id' => $customer->id,
                'customer_id' => $customer->id,
                'code' => $customer->code,
                'name' => $customer->name ?: 'Walk-in',
                'phone' => $customer->phone,
                'order_count' => $customerOrders->count(),
                'total_sales' => (int) $customerOrders->sum('total'),
                'total_paid' => (int) $customerOrders->sum(fn (Order $order) => $order->payments->sum('amount')),
                'outstanding' => max(0, (int) ($balances[$customer->id] ?? $customer->current_balance)),
                'total_returned' => 0,
            ];
        })->filter()->sortByDesc('total_sales')->values();

        $rows = $rows->values()->map(function (array $row, int $index): array {
            $row['rank'] = $index + 1;
            return $row;
        });

        return [
            'rows' => $rows,
            'kpis' => [
                'customers' => $rows->count(),
                'orders' => (int) $rows->sum('order_count'),
                'sales' => (int) $rows->sum('total_sales'),
                'paid' => (int) $rows->sum('total_paid'),
                'outstanding' => (int) $rows->sum('outstanding'),
            ],
        ];
    }

    /**
     * Order-level detail for the customer report. This intentionally includes
     * open and voided orders as well as completed ones; the status filter lets
     * the user narrow it, while the report remains useful for tracing a bill
     * from the moment it was created through settlement.
     *
     * @return array{rows: Collection, kpis: array<string, mixed>}
     */
    protected function orderReport(Request $request, string $from, string $to): array
    {
        $query = Order::query()
            ->with([
                'customer:id,name,code,phone,customer_group',
                'cashier:id,name',
                'invoice',
                'payments.paymentMethod',
                'splits',
            ])
            ->withCount(['items as items_count' => fn (Builder $items) => $items->where('is_voided', false)])
            ->whereDate('created_at', '>=', $from)
            ->whereDate('created_at', '<=', $to)
            ->orderByDesc('created_at')
            ->orderByDesc('order_number');

        if ($customerId = $request->query('customer_id')) {
            $query->where('customer_id', $customerId);
        }
        if ($status = trim((string) $request->query('status'))) {
            if (array_key_exists($status, self::ORDER_STATUSES)) {
                $query->where('status', $status);
            }
        }
        if ($type = trim((string) $request->query('order_type'))) {
            if (array_key_exists($type, self::ORDER_TYPES)) {
                $query->where('order_type', $type);
            }
        }
        if ($term = trim((string) $request->query('q'))) {
            $like = "%{$term}%";
            $query->where(function (Builder $order) use ($like) {
                $order->where('order_number', 'like', $like)
                    ->orWhere('customer_name', 'like', $like)
                    ->orWhere('customer_phone', 'like', $like)
                    ->orWhere('table_label', 'like', $like)
                    ->orWhere('external_reference', 'like', $like)
                    ->orWhere('notes', 'like', $like)
                    ->orWhereHas('invoice', fn (Builder $invoice) => $invoice->where('invoice_number', 'like', $like))
                    ->orWhereHas('customer', fn (Builder $customer) => $customer
                        ->where('name', 'like', $like)
                        ->orWhere('code', 'like', $like)
                        ->orWhere('phone', 'like', $like));
            });
        }

        $orders = $query->get([
            'id', 'order_number', 'order_type', 'status', 'customer_id',
            'customer_name', 'customer_phone', 'table_label', 'subtotal',
            'discount_total', 'tax_total', 'delivery_fee', 'rounding_adjustment',
            'total', 'created_at', 'completed_at', 'voided_at', 'void_reason',
            'cashier_id', 'notes', 'external_reference',
        ]);

        $rows = $orders->map(function (Order $order): array {
            $payments = $order->payments;
            $splitPaid = (int) $order->splits->where('status', 'paid')->sum('amount');
            $paymentDetails = $payments->map(fn ($payment) => [
                'code' => strtolower((string) ($payment->paymentMethod?->code ?: 'unknown')),
                'method' => $payment->paymentMethod?->name ?: 'Unknown',
                'amount' => (int) $payment->amount,
                'tendered' => $payment->tendered !== null ? (int) $payment->tendered : null,
                'change' => $payment->change !== null ? (int) $payment->change : null,
                'reference' => $payment->reference,
            ])->values();

            if ($splitPaid > 0) {
                $paymentDetails->push([
                    'code' => 'split',
                    'method' => 'Split bill',
                    'amount' => $splitPaid,
                    'tendered' => null,
                    'change' => null,
                    'reference' => null,
                ]);
            }

            // "On account" is saved as a payment row because checkout needs
            // every tender to add up to the bill. It is credit, however, not
            // money received. Keep it out of Paid and report it separately.
            $onCredit = (int) $paymentDetails
                ->where('code', CheckoutService::METHOD_ON_ACCOUNT)
                ->sum('amount');
            $paidDetails = $paymentDetails
                ->where('code', '!=', CheckoutService::METHOD_ON_ACCOUNT)
                ->values();
            $paid = (int) $paidDetails->sum('amount');

            $paymentMethods = $paidDetails
                ->groupBy('method')
                ->map(fn (Collection $methodPayments, string $method) => [
                    'method' => $method,
                    'amount' => (int) $methodPayments->sum('amount'),
                    'count' => $methodPayments->count(),
                ])->values();
            $cash = (int) $payments->filter(function ($payment): bool {
                $code = strtolower((string) ($payment->paymentMethod?->code ?: $payment->paymentMethod?->name));
                return in_array($code, ['cash', 'cod'], true);
            })->sum('amount');

            return [
                'id' => $order->id,
                'order_number' => (int) $order->order_number,
                'invoice_number' => $order->invoice?->invoice_number,
                'customer_id' => $order->customer_id,
                'customer_name' => $order->customer?->name ?: ($order->customer_name ?: 'Walk-in'),
                'customer_code' => $order->customer?->code,
                'customer_phone' => $order->customer?->phone ?: $order->customer_phone,
                'order_type' => $order->order_type,
                'order_type_label' => self::ORDER_TYPES[$order->order_type] ?? ucfirst(str_replace('_', ' ', (string) $order->order_type)),
                'status' => $order->status,
                'items_count' => (int) $order->items_count,
                'table_label' => $order->table_label,
                'cashier' => $order->cashier?->name,
                'subtotal' => (int) $order->subtotal,
                'discount_total' => (int) $order->discount_total,
                'tax_total' => (int) $order->tax_total,
                'delivery_fee' => (int) $order->delivery_fee,
                'rounding_adjustment' => (int) $order->rounding_adjustment,
                'total' => (int) $order->total,
                'amount_paid' => $paid,
                'on_credit' => $onCredit,
                'balance_due' => $onCredit,
                'cash_paid' => $cash,
                'payment_count' => $paidDetails->count(),
                'payment_methods' => $paymentMethods,
                'payment_details' => $paidDetails,
                'external_reference' => $order->external_reference,
                'notes' => $order->notes,
                'void_reason' => $order->void_reason,
                'created_at' => BusinessDayService::localTime($order->created_at),
                'completed_at' => BusinessDayService::localTime($order->completed_at),
                'voided_at' => BusinessDayService::localTime($order->voided_at),
            ];
        })->values();

        return [
            'rows' => $rows,
            'kpis' => [
                'orders' => $rows->count(),
                'order_total' => (int) $rows->sum('total'),
                'paid' => (int) $rows->sum('amount_paid'),
                'on_credit' => (int) $rows->sum('on_credit'),
                'cash' => (int) $rows->sum('cash_paid'),
            ],
        ];
    }

    /** @param Collection<int, Customer> $customers @return array<int, int> */
    protected function balances(Collection $customers): array
    {
        if ($customers->isEmpty()) {
            return [];
        }

        $ids = $customers->pluck('id');
        $balances = CustomerTransaction::query()
            ->whereIn('customer_id', $ids)
            ->selectRaw("customer_id, COALESCE(SUM(CASE WHEN type = 'debit' THEN amount ELSE -amount END), 0) AS balance")
            ->groupBy('customer_id')
            ->pluck('balance', 'customer_id')
            ->map(fn ($balance) => (int) $balance)
            ->all();
        $withHistory = CustomerTransaction::withoutGlobalScopes()
            ->whereIn('customer_id', $ids)
            ->pluck('customer_id')->unique();
        foreach ($customers as $customer) {
            if (! array_key_exists($customer->id, $balances)) {
                $balances[$customer->id] = $withHistory->contains($customer->id)
                    ? 0
                    : (int) $customer->current_balance;
            }
        }
        return $balances;
    }

    protected function methodLabel(?string $method): string
    {
        return match ($method) {
            CustomerPayment::METHOD_CASH => 'Cash',
            CustomerPayment::METHOD_BANK => 'Bank transfer',
            CustomerPayment::METHOD_CARD => 'Card',
            CustomerPayment::METHOD_CHEQUE => 'Cheque',
            CustomerPayment::METHOD_OTHER => 'Other',
            default => $method ? ucfirst(str_replace('_', ' ', $method)) : 'Unknown',
        };
    }
}