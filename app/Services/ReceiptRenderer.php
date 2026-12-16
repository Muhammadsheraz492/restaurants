<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\CashMovement;
use App\Models\KitchenTicket;
use App\Models\Order;
use App\Models\RegisterSession;
use App\Services\BillCalculator;
use App\Services\BrandingService;
use App\Services\DeliveryService;
use App\Support\Money;

/**
 * Builds a structured 80mm receipt payload from a completed order. The print
 * worker turns this into ESC/POS bytes. Fiscal directives are included only
 * when the tenant has fiscalisation enabled.
 */
class ReceiptRenderer
{
    public function __construct(
        protected BrandingService $branding,
        protected BillCalculator $bills,
        protected BusinessDayService $businessDays,
        protected FiscalService $fiscal,
    ) {
    }

    /** @return array<string, mixed> */
    public function forOrder(Order $order): array
    {
        $order->loadMissing([
            'items' => fn ($q) => $q->where('is_voided', false),
            'items.modifiers',
            'items.halves',
            'payments.paymentMethod',
            'invoice',
            'branch',
            'cashier',
            'customer',
            'customerAddress',
            'delivery.rider',
            'delivery.zone',
        ]);

        $currency = (string) config('pos.receipt.currency', 'Rs');
        $fmt = fn (int $paisa) => Money::fromPaisa($paisa)->format($currency);
        $taxSplit = $this->bills->totals($order->items->where('is_voided', false), (int) $order->discount_total, (int) $order->delivery_fee);

        $lines = [];
        // The parts of each deal, gathered by the key that ties them together.
        // A deal is stored as one order line per part so each part keeps its
        // own recipe and stock, but on paper it is ONE thing the guest bought.
        $deals = [];
        foreach ($order->items as $item) {
            $qty = (int) $item->quantity;

            if ($item->combo_line_key) {
                if (! isset($deals[$item->combo_line_key])) {
                    // Hold its place, so the deal prints where it was rung up.
                    $lines[] = ['__deal' => $item->combo_line_key];
                }
                $deals[$item->combo_line_key][] = $item;

                continue;
            }

            // An add-on is priced money the guest is paying for, so it gets its
            // own line with its own total rather than a bare "+ 7up" hanging
            // under the dish. `line_total` on the order item already includes
            // every modifier, so the dish's OWN money has to be separated out
            // here or the printed lines would not sum to the subtotal.
            $modifiers = $item->modifiers->map(function ($m) use ($fmt, $item) {
                // An add-on's quantity is per dish, so the line carries it once
                // for every dish: its money is its price x that count.
                $count = $m->lineQuantity($item);
                $value = (int) $m->price_delta * $count;

                return [
                    'name' => $m->name,
                    'quantity' => $count,
                    'price_delta' => $value,
                    'line_total_formatted' => $fmt($value),
                ];
            })->values()->all();

            $ownTotal = (int) $item->unit_price * $qty;

            $lines[] = [
                'name' => $item->name,
                'quantity' => $qty,
                'unit_price' => (int) $item->unit_price,
                // Every other money key here is a formatted string; this one
                // was the lone raw paisa figure, which is how the Price column
                // came to print Rs 500.00 as "50,000".
                'unit_price_formatted' => $fmt((int) $item->unit_price),
                // What the whole line cost, add-ons included — kept for reports
                // and anything that needs the line as one figure.
                'line_total' => (int) $item->line_total,
                'line_total_formatted' => $fmt((int) $item->line_total),
                // What the dish alone cost; this is what prints beside its name.
                'own_total' => $ownTotal,
                'own_total_formatted' => $fmt($ownTotal),
                'line_discount' => (int) $item->line_discount,
                'line_discount_formatted' => $fmt((int) $item->line_discount),
                'modifiers' => $modifiers,
                'halves' => $item->halves->map(fn ($h) => [
                    'name' => $h->name,
                    'multiplier' => (float) $h->multiplier,
                ])->values()->all(),
            ];
        }

        $lines = array_map(
            fn (array $line) => isset($line['__deal']) ? $this->dealLine($deals[$line['__deal']], $fmt) : $line,
            $lines,
        );

        $payments = $order->payments->map(function ($p) use ($fmt) {
            $code = $p->paymentMethod?->code;
            $tendered = $p->tendered !== null ? (int) $p->tendered : null;
            $change = $p->change !== null ? (int) $p->change : null;

            return [
                'method' => $p->paymentMethod?->name ?? 'Payment',
                'code' => $code,
                'amount' => (int) $p->amount,
                'amount_formatted' => $fmt((int) $p->amount),
                'tendered' => $tendered,
                'tendered_formatted' => $tendered !== null ? $fmt($tendered) : null,
                'change' => $change,
                'change_formatted' => $change !== null ? $fmt($change) : null,
                'reference' => $p->reference,
                'is_account' => $code === 'account',
                'is_cod' => $code === DeliveryService::METHOD_COD,
            ];
        })->values()->all();

        $onCredit = (int) collect($payments)->where('is_account', true)->sum('amount');
        $paid = (int) collect($payments)->where('is_account', false)->sum('amount');
        $received = (int) collect($payments)->where('is_account', false)->sum(fn ($p) => $p['tendered'] ?? $p['amount']);
        $change = (int) collect($payments)->sum(fn ($p) => $p['change'] ?? 0);
        $due = max(0, (int) $order->total - $paid - $onCredit);

        $status = match (true) {
            $order->status === Order::STATUS_VOIDED => 'VOIDED',
            $due > 0 => 'UNPAID',
            $onCredit > 0 && $paid === 0 => 'UNPAID',
            $onCredit > 0 => 'PARTIAL',
            default => 'PAID',
        };
        // The heading over the tender lines: Payment, Partial Payment, Credit Sale.
        $saleType = match (true) {
            $onCredit > 0 && $paid === 0 => 'Credit Sale',
            $onCredit > 0 => 'Partial Payment',
            default => 'Payment',
        };

        $customer = $order->customer;
        $customerBalance = $customer
            ? $customer->balanceForBranch($order->branch_id ? (int) $order->branch_id : null)
            : 0;
        $credit = ($customer && $onCredit > 0) ? [
            'previous_balance' => $customerBalance - $onCredit,
            'previous_balance_formatted' => $fmt($customerBalance - $onCredit),
            'this_sale' => $onCredit,
            'this_sale_formatted' => $fmt($onCredit),
            'outstanding' => $customerBalance,
            'outstanding_formatted' => $fmt($customerBalance),
        ] : null;

        $delivery = $order->delivery;
        $address = $order->customerAddress;

        return [
            'kind' => 'receipt',
            'header' => $this->header($order->branch, $order->tenant_id),
            'meta' => [
                'invoice_number' => $order->invoice?->invoice_number,
                'order_number' => (int) $order->order_number,
                'order_type' => $order->order_type,
                'order_type_label' => self::TYPE_LABELS[$order->order_type] ?? ucfirst(str_replace('_', ' ', (string) $order->order_type)),
                'table' => $order->table_label,
                'customer' => $customer?->name ?? $order->customer_name,
                'customer_phone' => $customer?->phone ?? $order->customer_phone,
                'address' => $order->order_type === Order::TYPE_DELIVERY ? $order->deliveryAddressLine() : null,
                'zone' => $delivery?->zone?->name,
                'rider' => $delivery?->rider?->name,
                'cashier' => $order->cashier?->name,
                'datetime' => $this->businessDays
                    ->localize($order->completed_at, $order->tenant_id, $order->branch_id)
                    ?->toDateTimeString(),
                'payment_status' => $status,
                'sale_type' => $saleType,
            ],
            'items' => $lines,
            'totals' => [
                'subtotal' => (int) $order->subtotal,
                'subtotal_formatted' => $fmt((int) $order->subtotal),
                'discount' => (int) $order->discount_total,
                'discount_formatted' => $fmt((int) $order->discount_total),
                'delivery_fee' => (int) $order->delivery_fee,
                'delivery_fee_formatted' => $fmt((int) $order->delivery_fee),
                'tax' => (int) $order->tax_total,
                'tax_formatted' => $fmt((int) $order->tax_total),
                'tax_inclusive' => $taxSplit['tax_inclusive'],
                'tax_inclusive_formatted' => $fmt($taxSplit['tax_inclusive']),
                'tax_exclusive' => $taxSplit['tax_exclusive'],
                'tax_exclusive_formatted' => $fmt($taxSplit['tax_exclusive']),
                'rounding' => (int) $order->rounding_adjustment,
                'rounding_formatted' => $fmt((int) $order->rounding_adjustment),
                'total' => (int) $order->total,
                'total_formatted' => $fmt((int) $order->total),
            ],
            'payments' => $payments,
            // The one-glance summary under the tender lines.
            'settlement' => [
                'paid' => $paid,
                'paid_formatted' => $fmt($paid),
                'received' => $received,
                'received_formatted' => $fmt($received),
                'change' => $change,
                'change_formatted' => $fmt($change),
                'on_credit' => $onCredit,
                'on_credit_formatted' => $fmt($onCredit),
                'due' => $due,
                'due_formatted' => $fmt($due),
            ],
            'credit' => $credit,
            // Phase 11 (FBR). Only a restaurant that invoices fiscally gets
            // the block at all — an empty "FBR Invoice #" line on everyone
            // else's receipts reads as a registration left unfinished.
            'fiscal' => [
                'enabled' => $order->invoice?->fiscal_number !== null || $this->fiscal->profileFor($order) !== null,
                'number' => $order->invoice?->fiscal_number,
                'qr' => $order->invoice?->fiscal_qr,
            ],
            ...$this->footerOf($order->tenant_id, $order->branch_id),
        ];
    }

    /** How an order type reads on paper. */
    public const TYPE_LABELS = [
        Order::TYPE_DINE_IN => 'Dine-in',
        Order::TYPE_TAKEAWAY => 'Takeaway',
        Order::TYPE_DELIVERY => 'Delivery',
        Order::TYPE_SELF_ORDER => 'Self-order',
        Order::TYPE_AGGREGATOR => 'Aggregator',
    ];

    /**
     * The block at the top of every receipt.
     *
     * The RESTAURANT's name is the title — that is what a guest needs to see,
     * and it is the one thing the old layout never printed: it headed every
     * receipt with the branch name instead, so a single-site restaurant handed
     * out bills that said "Main Branch" and never named the business at all.
     *
     * The branch is a subtitle underneath, and only when it says something the
     * title does not: an outlet called the same thing as the business would
     * otherwise print twice.
     *
     * @return array<string, mixed>
     */
    /**
     * The letterhead, for anything outside this class that has to print one —
     * the till builds its own kitchen slip in the browser and needs the same
     * name over the door as the receipt carries.
     *
     * @return array<string, mixed>
     */
    public function headerFor(?Branch $branch, ?int $tenantId = null): array
    {
        return $this->header($branch, $tenantId);
    }

    protected function header(?Branch $branch, ?int $tenantId = null): array
    {
        $settings = $this->branding->receipt($tenantId, $branch?->id);
        $brand = $this->branding->branding($tenantId);
        $business = $brand['business_name'];
        $branchName = $branch?->name;

        return [
            'business' => $business,
            'branch' => ($settings['show_branch'] && $branchName && $branchName !== $business) ? $branchName : null,
            'address' => $settings['show_address'] ? $branch?->address : null,
            'phone' => $settings['show_phone'] ? $branch?->phone : null,
            'lines' => $settings['header_lines'],
            'logo_url' => $settings['show_logo'] ? $brand['logo_url'] : null,
        ];
    }

    /**
     * A made-up receipt used by the Printing screen: the preview when the
     * tenant has no completed sale yet, and the payload behind "Test print".
     *
     * It is deliberately awkward — a long item name, a modifier, a half-and-half
     * line, a discount and change due — because a test print is only useful if
     * it exercises the parts of the layout that actually go wrong on real paper:
     * column alignment and the width of the widest line.
     *
     * @return array<string, mixed>
     */
    public function sample(?Branch $branch = null): array
    {
        $currency = (string) config('pos.receipt.currency', 'Rs');
        $fmt = fn (int $paisa) => Money::fromPaisa($paisa)->format($currency);

        return [
            'kind' => 'receipt',
            'is_sample' => true,
            'header' => $this->header($branch),
            'meta' => [
                'invoice_number' => 'TEST-000000',
                'order_number' => 0,
                'order_type' => 'dine_in',
                'order_type_label' => 'Dine-in',
                'table' => 'T1',
                'customer' => 'Walk-in guest',
                'customer_phone' => '0300 0000000',
                'cashier' => 'Test print',
                'datetime' => $branch
                    ? $this->businessDays->nowFor($branch->tenant_id, $branch->id)->toDateTimeString()
                    : now()->toDateTimeString(),
                'payment_status' => 'PAID',
                'sale_type' => 'Payment',
            ],
            'items' => [
                [
                    'name' => 'Chicken Fajita Pizza (Large)',
                    'quantity' => 1,
                    'unit_price' => 220000,
                    'unit_price_formatted' => $fmt(220000),
                    'line_total' => 235000,
                    'line_total_formatted' => $fmt(235000),
                    'own_total' => 220000,
                    'own_total_formatted' => $fmt(220000),
                    'modifiers' => [[
                        'name' => 'Extra cheese', 'quantity' => 1,
                        'price_delta' => 15000, 'line_total_formatted' => $fmt(15000),
                    ]],
                    'halves' => [],
                ],
                [
                    'name' => '½ Pepperoni / ½ Veg Supreme',
                    'quantity' => 1,
                    'unit_price' => 195000,
                    'unit_price_formatted' => $fmt(195000),
                    'line_total' => 195000,
                    'line_total_formatted' => $fmt(195000),
                    'own_total' => 195000,
                    'own_total_formatted' => $fmt(195000),
                    'modifiers' => [],
                    'halves' => [['name' => 'Pepperoni', 'multiplier' => 0.5], ['name' => 'Veg Supreme', 'multiplier' => 0.5]],
                ],
                [
                    'name' => 'Plain Fries (Small)',
                    'quantity' => 2,
                    'unit_price' => 20000,
                    'unit_price_formatted' => $fmt(20000),
                    'line_total' => 40000,
                    'line_total_formatted' => $fmt(40000),
                    'own_total' => 40000,
                    'own_total_formatted' => $fmt(40000),
                    'modifiers' => [],
                    'halves' => [],
                ],
            ],
            'totals' => [
                'subtotal' => 470000,
                'subtotal_formatted' => $fmt(470000),
                'discount' => 45500,
                'discount_formatted' => $fmt(45500),
                'tax' => 67920,
                'tax_formatted' => $fmt(67920),
                'tax_inclusive' => 0,
                'tax_inclusive_formatted' => $fmt(0),
                'tax_exclusive' => 67920,
                'tax_exclusive_formatted' => $fmt(67920),
                'rounding' => -20,
                'rounding_formatted' => $fmt(-20),
                'total' => 492400,
                'total_formatted' => $fmt(492400),
            ],
            'payments' => [[
                'method' => 'Cash',
                'code' => 'cash',
                'amount' => 492400,
                'amount_formatted' => $fmt(492400),
                'tendered' => 500000,
                'tendered_formatted' => $fmt(500000),
                'change' => 7600,
                'change_formatted' => $fmt(7600),
                'reference' => null,
                'is_account' => false,
                'is_cod' => false,
            ]],
            'settlement' => [
                'paid' => 492400, 'paid_formatted' => $fmt(492400),
                'received' => 500000, 'received_formatted' => $fmt(500000),
                'change' => 7600, 'change_formatted' => $fmt(7600),
                'on_credit' => 0, 'on_credit_formatted' => $fmt(0),
                'due' => 0, 'due_formatted' => $fmt(0),
            ],
            'credit' => null,
            'fiscal' => ['enabled' => false, 'number' => null, 'qr' => null],
            ...$this->footerOf($branch?->tenant_id, $branch?->id),
        ];
    }

    /**
     * Build a structured X/Z report payload from a session summary (see
     * RegisterSessionService::summary). The print worker turns the sections
     * into ESC/POS rows. X = mid-shift snapshot; Z = final close report.
     *
     * @param  array<string, mixed>  $summary
     * @return array<string, mixed>
     */
    public function forRegisterReport(RegisterSession $session, array $summary): array
    {
        $currency = (string) config('pos.receipt.currency', 'Rs');
        $fmt = fn (int $paisa) => Money::fromPaisa($paisa)->format($currency);
        $signed = fn (int $paisa, string $dir) => ($dir === CashMovement::DIRECTION_OUT ? '-' : '').$fmt($paisa);

        $s = $summary['session'];
        $orders = $summary['orders'];
        $cash = $summary['cash'];
        $isZ = ($summary['report_type'] ?? 'X') === 'Z';
        $orders += ['gross' => $orders['subtotal'] ?? 0, 'net' => ($orders['subtotal'] ?? 0) - ($orders['discount'] ?? 0),
            'tax_added' => $orders['tax'] ?? 0, 'tax_included' => 0, 'delivery_fees' => 0, 'rounding' => 0];

        $tenderRows = collect($summary['tenders'])->map(fn ($t) => [
            'label' => $t['method'].' ('.$t['count'].')',
            'value' => $fmt($t['amount']),
        ])->values()->all();

        $movementRows = collect($summary['movements'])->map(fn ($m) => [
            'label' => ucwords(str_replace('_', ' ', $m['type'])).' ('.$m['count'].')',
            'value' => $signed($m['amount'], $m['direction']),
        ])->values()->all();

        $cashRows = [];
        // The drawer started with what was COUNTED; if that differs from what
        // was issued, both are printed so the gap is on the record.
        if (($cash['float_variance'] ?? 0) !== 0) {
            $cashRows[] = ['label' => 'Float issued', 'value' => $fmt($cash['issued_float'])];
        }
        $cashRows = [
            ...$cashRows,
            ['label' => ($cash['float_variance'] ?? 0) !== 0 ? 'Opening float (counted)' : 'Opening float', 'value' => $fmt($cash['opening_float'])],
            ['label' => 'Cash sales', 'value' => $fmt($cash['cash_sales'])],
            ['label' => 'Cash in', 'value' => $fmt($cash['cash_in'])],
            ['label' => 'Cash out', 'value' => '-'.$fmt($cash['cash_out'])],
            ['label' => 'Expected in drawer', 'value' => $fmt($cash['expected']), 'emphasis' => true],
        ];
        if ($cash['counted'] !== null) {
            $cashRows[] = ['label' => 'Counted', 'value' => $fmt($cash['counted'])];
            $cashRows[] = ['label' => 'Variance', 'value' => $fmt($cash['variance']), 'emphasis' => true];
        }

        return [
            'kind' => 'report',
            'report_type' => $summary['report_type'] ?? 'X',
            'title' => $isZ ? 'Z-REPORT (SESSION CLOSE)' : 'X-REPORT',
            'header' => [
                'business' => $s['branch'] ?? config('app.name'),
            ],
            'meta' => array_values(array_filter([
                ['label' => 'Session', 'value' => '#'.$s['id']],
                $s['terminal'] ? ['label' => 'Terminal', 'value' => $s['terminal']] : null,
                ['label' => 'Business date', 'value' => $s['business_date'] ?? '-'],
                ['label' => 'Cashier', 'value' => $s['cashier'] ?? '-'],
                ['label' => 'Opened', 'value' => $s['opened_at'] ?? '-'],
                $isZ ? ['label' => 'Closed', 'value' => $s['closed_at'] ?? '-'] : null,
                ($isZ && $s['closed_by']) ? ['label' => 'Closed by', 'value' => $s['closed_by']] : null,
            ])),
            'sections' => [
                ['title' => 'SALES BY TENDER', 'rows' => $tenderRows ?: [['label' => 'No sales', 'value' => '']]],
                ['title' => 'ORDERS', 'rows' => [
                    ['label' => 'Completed orders', 'value' => (string) $orders['count']],
                    ['label' => 'Voided orders', 'value' => (string) $orders['voided']],
                    ...$this->orderRows($orders, $fmt),
                ]],
                ['title' => 'CASH MOVEMENTS', 'rows' => $movementRows ?: [['label' => 'None', 'value' => '']]],
                ['title' => 'CASH RECONCILIATION', 'rows' => $cashRows],
            ],
            'footer' => 'Printed '.$this->businessDays
                ->nowFor($session->tenant_id, $session->branch_id)
                ->toDateTimeString(),
        ];
    }

    /**
     * Build a kitchen ticket (KOT) payload from a fired ticket. No prices — the
     * kitchen only needs station, order reference, and what to make, with
     * modifiers and half-and-half called out prominently.
     *
     * @return array<string, mixed>
     */
    public function forKitchenTicket(KitchenTicket $ticket): array
    {
        $ticket->loadMissing(['items', 'station', 'order.branch']);

        $items = $ticket->items->map(fn ($item) => [
            'name' => $item->name,
            'quantity' => (int) $item->quantity,
            'modifiers' => collect($item->modifiers ?? [])
                ->map(fn ($m) => ((int) ($m['quantity'] ?? 1) > 1 ? ((int) $m['quantity']).' x ' : '').($m['name'] ?? ''))
                ->all(),
            'halves' => collect($item->halves ?? [])->pluck('name')->all(),
            'is_half_and_half' => (bool) $item->is_half_and_half,
            'notes' => $item->notes,
        ])->values()->all();

        return [
            'kind' => 'kitchen',
            // A slip that names the business is worth having when several
            // outlets share a kitchen, or a delivery rider is handed one.
            'header' => $this->header($ticket->order?->branch, $ticket->tenant_id),
            'station' => $ticket->station?->name ?? 'Kitchen',
            'meta' => array_values(array_filter([
                ['label' => 'Order #', 'value' => (string) $ticket->order_number],
                $ticket->order_type ? ['label' => 'Type', 'value' => $ticket->order_type] : null,
                $ticket->table_label ? ['label' => 'Table', 'value' => $ticket->table_label] : null,
                ['label' => 'Time', 'value' => $this->businessDays
                    ->nowFor($ticket->tenant_id, $ticket->branch_id)
                    ->format('H:i')],
            ])),
            'items' => $items,
            'notes' => $ticket->notes,
        ];
    }
    /**
     * The ORDERS lines of an X/Z report, in an order that adds up on paper:
     * gross − discounts = net, then what the guest paid on top of it.
     *
     * @param  array<string, int>  $o
     * @return list<array{label: string, value: string}>
     */
    protected function orderRows(array $o, callable $fmt): array
    {
        $rows = [
            ['label' => 'Gross sales', 'value' => $fmt($o['gross'])],
            ['label' => 'Discounts', 'value' => '-'.$fmt($o['discount'])],
            ['label' => 'Net sales', 'value' => $fmt($o['net'])],
            ['label' => 'Tax added', 'value' => $fmt($o['tax_added'])],
        ];
        if ($o['delivery_fees'] !== 0) {
            $rows[] = ['label' => 'Delivery fees', 'value' => $fmt($o['delivery_fees'])];
        }
        if ($o['rounding'] !== 0) {
            $rows[] = ['label' => 'Rounding', 'value' => $fmt($o['rounding'])];
        }
        $rows[] = ['label' => 'Total collected', 'value' => $fmt($o['total'])];
        if ($o['tax_included'] > 0) {
            $rows[] = ['label' => 'Tax included in prices', 'value' => $fmt($o['tax_included'])];
        }

        return $rows;
    }

    /**
     * One receipt line for a deal: its name, how many, and what it cost —
     * the parts listed under it without prices.
     *
     * Each part is stored with its SHARE of the deal price (950 + 647.73 +
     * 302.27 for a Rs 1,900 deal). Those shares are bookkeeping for food cost
     * and reports; printed, they read as three odd prices the guest never
     * agreed to. Paid add-ons on a part keep their own priced lines.
     *
     * @param  array<int, \App\Models\OrderItem>  $parts
     * @return array<string, mixed>
     */
    /**
     * How many of a deal one group of order lines is: each part's quantity
     * over what ONE deal gives of it (a "Shawarma Duo" slot gives 2). Falls
     * back to the parts' common factor when the deal has been deleted.
     * Shared by the receipt and the kitchen ticket (order payload).
     *
     * @param  array<int, \App\Models\OrderItem>  $parts  lines with one combo_line_key
     */
    public function dealQuantity(array $parts): int
    {
        if ($parts === []) {
            return 1;
        }

        $perDeal = [];
        $combo = $parts[0]->combo?->loadMissing('slots.options');
        foreach ($parts as $part) {
            $slot = $combo?->slots->first(
                fn ($s) => $s->options->contains('menu_item_variant_id', $part->variant_id),
            );
            $perDeal[$part->id] = max(1, (int) ($slot->quantity ?? 1));
        }

        return $combo
            ? max(1, min(array_map(fn ($p) => intdiv((int) $p->quantity, $perDeal[$p->id]) ?: 1, $parts)))
            : max(1, array_reduce($parts, fn ($g, $p) => $this->gcd($g, (int) $p->quantity), 0));
    }

    protected function dealLine(array $parts, callable $fmt): array
    {
        $first = $parts[0];

        // The deal's name as it was sold, from the snapshot on the line
        // ("Pizza & Pasta Night · Spaghetti Bolognese"), so a deal renamed or
        // deleted since still reprints as the guest bought it.
        $name = str_contains($first->name, ' · ')
            ? strstr($first->name, ' · ', true)
            : ($first->combo?->name ?? 'Deal');

        $dealQty = $this->dealQuantity($parts);

        $own = 0;
        $total = 0;
        $discount = 0;
        $components = [];
        $modifiers = [];
        foreach ($parts as $part) {
            $own += (int) $part->unit_price * (int) $part->quantity;
            $total += (int) $part->line_total;
            $discount += (int) $part->line_discount;

            $partName = str_contains($part->name, ' · ') ? substr(strstr($part->name, ' · '), strlen(' · ')) : $part->name;
            $components[] = [
                // Per deal, so "2 x Shawarma Duo" lists "1 x …" under it as the
                // guest would count it, not the kitchen's total.
                'quantity' => intdiv((int) $part->quantity, $dealQty) ?: (int) $part->quantity,
                'name' => $partName,
            ];

            foreach ($part->modifiers as $m) {
                $count = $m->lineQuantity($part);
                $value = (int) $m->price_delta * $count;
                $modifiers[] = [
                    'name' => $m->name,
                    'quantity' => $count,
                    'price_delta' => $value,
                    'line_total_formatted' => $fmt($value),
                ];
            }
        }

        $unit = intdiv($own, $dealQty);

        return [
            'name' => $name,
            'quantity' => $dealQty,
            'unit_price' => $unit,
            'unit_price_formatted' => $fmt($unit),
            'line_total' => $total,
            'line_total_formatted' => $fmt($total),
            'own_total' => $own,
            'own_total_formatted' => $fmt($own),
            'line_discount' => $discount,
            'line_discount_formatted' => $fmt($discount),
            'modifiers' => $modifiers,
            'halves' => [],
            'components' => $components,
            'is_deal' => true,
        ];
    }

    private function gcd(int $a, int $b): int
    {
        return $b === 0 ? $a : $this->gcd($b, $a % $b);
    }

    /**
     * The receipt's closing lines for a branch: the list, plus the first line
     * as `footer` for anything still reading the single value.
     *
     * @return array{footer: string, footer_lines: array<int, string>}
     */
    protected function footerOf(?int $tenantId, ?int $branchId): array
    {
        $settings = $this->branding->receipt($tenantId, $branchId);

        return ['footer' => $settings['footer'], 'footer_lines' => $settings['footer_lines']];
    }
}
