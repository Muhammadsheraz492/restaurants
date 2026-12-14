<?php

namespace App\Services;

use App\Models\Approval;
use App\Models\Attendance;
use App\Models\Expense;
use App\Models\GoodsReceiptLine;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PayrollRun;
use App\Models\Payment;
use App\Models\RegisterSession;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The Phase 10 report suite. Every report takes the same filter shape
 * (branch + business-date range) and returns the same envelope
 * (columns, rows, totals), so one screen and one CSV exporter serve all of them.
 *
 * Reports that also exist as their own Phase 3–6 endpoints are re-expressed
 * here rather than delegated, because those endpoints predate branch filtering
 * and return bespoke shapes; the suite needs one consistent contract. Each
 * result also carries the five-or-fewer KPI values used by the suite header.
 */
class ReportSuiteService
{
    /**
     * The catalogue the UI lists. Key => [label, description].
     *
     * @return array<string, array{label:string, description:string}>
     */
    public static function catalogue(): array
    {
        return [
            'hourly_sales' => ['label' => 'Hourly sales heatmap', 'description' => 'Which hours of which days actually make money'],
            'food_cost_trend' => ['label' => 'Food cost trend', 'description' => 'Cost of goods sold against net sales, by day'],
            'cash_variance' => ['label' => 'Cash variance by cashier', 'description' => 'Drawer shortages and overs at close'],
            'shift_closing' => ['label' => 'Cashier shift closing', 'description' => 'Every shift with sales, cash count and closing variance'],
            'supplier_drift' => ['label' => 'Supplier price drift', 'description' => 'What each supplier is quietly charging over time'],
            'payroll_vs_sales' => ['label' => 'Payroll vs sales %', 'description' => 'Labour cost as a share of what the room took'],
            'tender_reconciliation' => ['label' => 'Tender reconciliation', 'description' => 'Payments received by tender and drawer impact'],
            'tax_summary' => ['label' => 'Tax summary', 'description' => 'Taxable sales and tax collected by rate'],
            'expense_summary' => ['label' => 'Expense summary', 'description' => 'Operating expenses by category and payment status'],
            'staff_performance' => ['label' => 'Cashier & waiter performance', 'description' => 'Sales, orders and discounts by cashier and waiter'],
        ];
    }

    /**
     * Run one report.
     *
     * @param  array{from:string, to:string, branch_id?:int|null}  $filters
     * @return array{columns: list<array{key:string,label:string,align?:string,format?:string}>, rows: list<array<string,mixed>>, totals: array<string,mixed>, kpis: list<array<string,mixed>>}
     */
    public function run(string $key, array $filters): array
    {
        $result = match ($key) {
            'hourly_sales' => $this->hourlySales($filters),
            // These legacy keys remain available to the scheduled daily
            // summary, but are intentionally omitted from the UI catalogue
            // because their dedicated reports already exist elsewhere.
            'item_mix' => $this->itemMix($filters),
            'food_cost_trend' => $this->foodCostTrend($filters),
            'voids_discounts' => $this->voidsAndDiscounts($filters),
            'cash_variance' => $this->cashVariance($filters),
            'shift_closing' => $this->shiftClosing($filters),
            'supplier_drift' => $this->supplierDrift($filters),
            'wastage_by_reason' => $this->wastageByReason($filters),
            'payroll_vs_sales' => $this->payrollVsSales($filters),
            'pnl_summary' => $this->profitAndLoss($filters),
            'tender_reconciliation' => $this->tenderReconciliation($filters),
            'tax_summary' => $this->taxSummary($filters),
            'expense_summary' => $this->expenseSummary($filters),
            'staff_performance' => $this->staffPerformance($filters),
            default => ['columns' => [], 'rows' => [], 'totals' => []],
        };

        $result['kpis'] = $this->kpis($key, $result);

        return $result;
    }

    protected function kpi(string $key, string $label, $value, string $format = 'number', string $sub = ''): array
    {
        return compact('key', 'label', 'value', 'format', 'sub');
    }

    /** The small, consistent headline row shown above every suite report. */
    protected function kpis(string $key, array $result): array
    {
        $totals = $result['totals'] ?? [];
        $rows = $result['rows'] ?? [];

        return match ($key) {
            'hourly_sales' => [
                $this->kpi('orders', 'Orders', (int) ($totals['orders'] ?? 0)),
                $this->kpi('sales', 'Sales', (int) ($totals['sales'] ?? 0), 'money'),
                $this->kpi('average_order', 'Avg order', ($totals['orders'] ?? 0) > 0 ? (int) round(($totals['sales'] ?? 0) / $totals['orders']) : 0, 'money'),
                $this->kpi('busiest_hour', 'Busiest hour', $this->busiestLabel($totals['busiest'] ?? null), 'text'),
                $this->kpi('busiest_sales', 'Busiest sales', (int) (($totals['busiest']['sales'] ?? 0)), 'money'),
            ],
            'food_cost_trend' => [
                $this->kpi('orders', 'Orders', (int) array_sum(array_column($rows, 'orders'))),
                $this->kpi('net_sales', 'Net sales', (int) ($totals['net_sales'] ?? 0), 'money'),
                $this->kpi('cogs', 'COGS', (int) ($totals['cogs'] ?? 0), 'money'),
                $this->kpi('gross_profit', 'Gross profit', (int) (($totals['net_sales'] ?? 0) - ($totals['cogs'] ?? 0)), 'money'),
                $this->kpi('food_cost_pct', 'Food cost', $totals['food_cost_pct'], 'percent'),
            ],
            'cash_variance' => [
                $this->kpi('cashiers', 'Cashiers', (int) ($totals['cashiers'] ?? count($rows))),
                $this->kpi('sessions', 'Sessions', (int) ($totals['sessions'] ?? 0)),
                $this->kpi('expected', 'Expected', (int) ($totals['expected'] ?? 0), 'money'),
                $this->kpi('counted', 'Counted', (int) ($totals['counted'] ?? 0), 'money'),
                $this->kpi('variance', 'Variance', (int) ($totals['variance'] ?? 0), 'money'),
            ],
            'shift_closing' => [
                $this->kpi('shifts', 'Shifts', (int) ($totals['shifts'] ?? count($rows))),
                $this->kpi('closed_shifts', 'Closed', (int) ($totals['closed_shifts'] ?? 0)),
                $this->kpi('sales', 'Sales', (int) ($totals['sales'] ?? 0), 'money'),
                $this->kpi('expected_cash', 'Expected cash', (int) ($totals['expected_cash'] ?? 0), 'money'),
                $this->kpi('variance', 'Variance', (int) ($totals['variance'] ?? 0), 'money'),
            ],
            'supplier_drift' => [
                $this->kpi('items', 'Items', (int) ($totals['items'] ?? count($rows))),
                $this->kpi('receipts', 'Receipts', (int) ($totals['receipts'] ?? 0)),
                $this->kpi('changed_items', 'Changed items', (int) ($totals['changed_items'] ?? 0)),
            ],
            'payroll_vs_sales' => [
                $this->kpi('sales', 'Sales', (int) ($rows[0]['sales'] ?? 0), 'money'),
                $this->kpi('payroll', 'Payroll', (int) ($rows[0]['payroll'] ?? 0), 'money'),
                $this->kpi('hours', 'Hours worked', (float) ($rows[0]['hours'] ?? 0)),
                $this->kpi('payroll_pct', 'Payroll', $rows[0]['payroll_pct'] ?? null, 'percent'),
                $this->kpi('sales_per_hour', 'Sales / hour', (int) ($rows[0]['sales_per_hour'] ?? 0), 'money'),
            ],
            'tender_reconciliation' => [
                $this->kpi('tenders', 'Tenders', count($rows)),
                $this->kpi('payments', 'Payments', (int) ($totals['payments'] ?? 0)),
                $this->kpi('amount', 'Tendered amount', (int) ($totals['amount'] ?? 0), 'money'),
                $this->kpi('cash_amount', 'Cash drawer', (int) ($totals['cash_amount'] ?? 0), 'money'),
                $this->kpi('non_cash_amount', 'Non-cash', (int) ($totals['non_cash_amount'] ?? 0), 'money'),
            ],
            'tax_summary' => [
                $this->kpi('rates', 'Tax rates', count($rows)),
                $this->kpi('orders', 'Orders', (int) ($totals['orders'] ?? 0)),
                $this->kpi('taxable_sales', 'Taxable sales', (int) ($totals['taxable_sales'] ?? 0), 'money'),
                $this->kpi('tax', 'Tax collected', (int) ($totals['tax'] ?? 0), 'money'),
                $this->kpi('total_sales', 'Sales incl. tax', (int) ($totals['total_sales'] ?? 0), 'money'),
            ],
            'expense_summary' => [
                $this->kpi('categories', 'Categories', count($rows)),
                $this->kpi('entries', 'Entries', (int) ($totals['entries'] ?? 0)),
                $this->kpi('total', 'Total expense', (int) ($totals['total'] ?? 0), 'money'),
                $this->kpi('paid', 'Paid', (int) ($totals['paid'] ?? 0), 'money'),
                $this->kpi('unpaid', 'Unpaid', (int) ($totals['unpaid'] ?? 0), 'money'),
            ],
            'staff_performance' => [
                $this->kpi('staff', 'Staff', (int) ($totals['staff'] ?? count($rows))),
                $this->kpi('orders', 'Orders', (int) ($totals['orders'] ?? 0)),
                $this->kpi('sales', 'Sales', (int) ($totals['sales'] ?? 0), 'money'),
                $this->kpi('average_order', 'Avg order', ($totals['orders'] ?? 0) > 0 ? (int) round(($totals['sales'] ?? 0) / $totals['orders']) : 0, 'money'),
                $this->kpi('discounts', 'Discounts', (int) ($totals['discounts'] ?? 0), 'money'),
            ],
            default => [],
        };
    }

    protected function busiestLabel($busiest): string
    {
        if (! is_array($busiest) || ! isset($busiest['hour'])) {
            return '—';
        }

        return sprintf('%s %02d:00', $busiest['day'] ?? 'Day', (int) $busiest['hour']);
    }

    /* ---- Shared query helpers ------------------------------------------ */

    /** Completed orders in range, optionally for one branch. */
    protected function completedOrders(array $f)
    {
        return Order::where('status', Order::STATUS_COMPLETED)
            ->tap(fn ($q) => $this->forBranch($q, $f))
            ->when($f['cashier_id'] ?? null, fn ($q, $cashier) => $q->where('cashier_id', $cashier))
            ->when($f['waiter_id'] ?? null, fn ($q, $waiter) => $q->where('waiter_id', $waiter))
            ->whereBetween('completed_at', [$f['from'].' 00:00:00', $f['to'].' 23:59:59']);
    }
    protected function forBranch($query, array $f, string $column = 'branch_id')
    {
        $branchId = $f['branch_id'] ?? null;

        if ($branchId === null || $branchId === '') {
            return $query;
        }

        return $query->where(function ($branch) use ($column, $branchId) {
            $branch->where($column, (int) $branchId)->orWhereNull($column);
        });
    }

    /* ---- Reports -------------------------------------------------------- */

    /**
     * Sales by weekday × hour. The heatmap the manager uses to decide staffing,
     * so it reports both money and order count per cell.
     */
    protected function hourlySales(array $f): array
    {
        $orders = $this->completedOrders($f)->get(['completed_at', 'total']);

        $cells = [];
        foreach ($orders as $order) {
            $at = $order->completed_at;
            if (! $at) {
                continue;
            }
            $key = $at->isoWeekday().'-'.$at->format('H');
            $cells[$key] ??= ['day' => $at->isoFormat('ddd'), 'iso_day' => $at->isoWeekday(), 'hour' => (int) $at->format('H'), 'orders' => 0, 'sales' => 0];
            $cells[$key]['orders']++;
            $cells[$key]['sales'] += (int) $order->total;
        }

        $rows = collect($cells)
            ->sortBy([['iso_day', 'asc'], ['hour', 'asc']])
            ->values()
            ->map(fn ($c) => $c + ['average' => $c['orders'] > 0 ? (int) round($c['sales'] / $c['orders']) : 0])
            ->all();

        return [
            'columns' => [
                ['key' => 'day', 'label' => 'Day'],
                ['key' => 'hour', 'label' => 'Hour', 'align' => 'right'],
                ['key' => 'orders', 'label' => 'Orders', 'align' => 'right'],
                ['key' => 'average', 'label' => 'Avg order', 'align' => 'right', 'format' => 'money'],
                ['key' => 'sales', 'label' => 'Sales', 'align' => 'right', 'format' => 'money'],
            ],
            'rows' => $rows,
            'totals' => [
                'orders' => array_sum(array_column($rows, 'orders')),
                'sales' => array_sum(array_column($rows, 'sales')),
                'busiest' => $rows ? collect($rows)->sortByDesc('sales')->first() : null,
            ],
        ];
    }

    /** What sells and what it earns: revenue less snapshotted food cost. */
    protected function itemMix(array $f): array
    {
        $orderIds = $this->completedOrders($f)->pluck('id');

        $rows = OrderItem::whereIn('order_id', $orderIds)
            ->where('is_voided', false)
            ->get()
            ->groupBy('name')
            ->map(function (Collection $lines, $name) {
                $revenue = (int) $lines->sum('line_total');
                $cost = (int) $lines->sum(fn (OrderItem $i) => $i->costOfSale());

                return [
                    'item' => $name,
                    'quantity' => (int) $lines->sum('quantity'),
                    'revenue' => $revenue,
                    'cost' => $cost,
                    'margin' => $revenue - $cost,
                    'margin_pct' => $revenue > 0 ? round(($revenue - $cost) / $revenue * 100, 2) : null,
                ];
            })
            ->values()
            ->sortByDesc('revenue')
            ->values()
            ->all();

        return [
            'columns' => [
                ['key' => 'item', 'label' => 'Item'],
                ['key' => 'quantity', 'label' => 'Qty', 'align' => 'right'],
                ['key' => 'revenue', 'label' => 'Revenue', 'align' => 'right', 'format' => 'money'],
                ['key' => 'cost', 'label' => 'Food cost', 'align' => 'right', 'format' => 'money'],
                ['key' => 'margin', 'label' => 'Margin', 'align' => 'right', 'format' => 'money'],
                ['key' => 'margin_pct', 'label' => 'Margin %', 'align' => 'right', 'format' => 'percent'],
            ],
            'rows' => $rows,
            'totals' => [
                'revenue' => array_sum(array_column($rows, 'revenue')),
                'cost' => array_sum(array_column($rows, 'cost')),
                'margin' => array_sum(array_column($rows, 'margin')),
            ],
        ];
    }

    /** COGS from the stock ledger against net sales, per business day. */
    protected function foodCostTrend(array $f): array
    {
        $cogs = StockMovement::where('type', StockMovement::TYPE_SALE)
            ->tap(fn ($q) => $this->forBranch($q, $f))
            ->whereBetween('business_date', [$f['from'], $f['to']])
            ->selectRaw('business_date as day, SUM(ABS(value)) as cogs')
            ->groupBy('day')
            ->pluck('cogs', 'day');

        $sales = $this->completedOrders($f)
            ->selectRaw('DATE(completed_at) as day, SUM(subtotal - discount_total) as net, COUNT(*) as orders')
            ->groupBy('day')
            ->get()
            ->keyBy(fn ($r) => (string) $r->day);

        $days = collect(array_unique(array_merge(
            array_map('strval', array_keys($cogs->all())),
            $sales->keys()->all(),
        )))->sort()->values();

        $rows = $days->map(function (string $day) use ($cogs, $sales) {
            $net = (int) ($sales[$day]->net ?? 0);
            $cost = (int) ($cogs[$day] ?? 0);

            return [
                'day' => $day,
                'orders' => (int) ($sales[$day]->orders ?? 0),
                'net_sales' => $net,
                'cogs' => $cost,
                'food_cost_pct' => $net > 0 ? round($cost / $net * 100, 2) : null,
            ];
        })->all();

        $net = array_sum(array_column($rows, 'net_sales'));
        $cost = array_sum(array_column($rows, 'cogs'));

        return [
            'columns' => [
                ['key' => 'day', 'label' => 'Day'],
                ['key' => 'orders', 'label' => 'Orders', 'align' => 'right'],
                ['key' => 'net_sales', 'label' => 'Net sales', 'align' => 'right', 'format' => 'money'],
                ['key' => 'cogs', 'label' => 'COGS', 'align' => 'right', 'format' => 'money'],
                ['key' => 'food_cost_pct', 'label' => 'Food cost %', 'align' => 'right', 'format' => 'percent'],
            ],
            'rows' => $rows,
            'totals' => [
                'net_sales' => $net,
                'cogs' => $cost,
                'food_cost_pct' => $net > 0 ? round($cost / $net * 100, 2) : null,
            ],
        ];
    }

    /** Voids and discounts side by side, per cashier. */
    protected function voidsAndDiscounts(array $f): array
    {
        $names = User::pluck('name', 'id');

        $voids = Approval::whereIn('action', [Approval::ACTION_VOID_LINE, Approval::ACTION_VOID_ORDER])
            ->tap(fn ($q) => $this->forBranch($q, $f))
            ->whereBetween('created_at', [$f['from'].' 00:00:00', $f['to'].' 23:59:59'])
            ->get()
            ->groupBy('requested_by')
            ->map->count();

        $discounts = $this->completedOrders($f)
            ->where('discount_total', '>', 0)
            ->get(['cashier_id', 'discount_total'])
            ->groupBy('cashier_id');

        $ids = collect($voids->keys())->merge($discounts->keys())->unique()->filter()->values();

        $rows = $ids->map(fn ($id) => [
            'cashier' => $names[$id] ?? 'Unknown',
            'voids' => (int) ($voids[$id] ?? 0),
            'discounted_orders' => (int) ($discounts[$id]?->count() ?? 0),
            'discount_given' => (int) ($discounts[$id]?->sum('discount_total') ?? 0),
        ])->sortByDesc('discount_given')->values()->all();

        return [
            'columns' => [
                ['key' => 'cashier', 'label' => 'Cashier'],
                ['key' => 'voids', 'label' => 'Voids', 'align' => 'right'],
                ['key' => 'discounted_orders', 'label' => 'Discounted orders', 'align' => 'right'],
                ['key' => 'discount_given', 'label' => 'Discount given', 'align' => 'right', 'format' => 'money'],
            ],
            'rows' => $rows,
            'totals' => [
                'voids' => array_sum(array_column($rows, 'voids')),
                'discount_given' => array_sum(array_column($rows, 'discount_given')),
            ],
        ];
    }

    /** Drawer shortages and overs at close, per cashier. */
    protected function cashVariance(array $f): array
    {
        $rows = RegisterSession::with('cashier')
            ->where('status', RegisterSession::STATUS_CLOSED)
            ->tap(fn ($q) => $this->forBranch($q, $f))
            ->whereBetween('business_date', [$f['from'], $f['to']])
            ->get()
            ->groupBy('cashier_id')
            ->map(function (Collection $sessions) {
                $variance = (int) $sessions->sum('variance');

                return [
                    'cashier' => $sessions->first()->cashier?->name ?? 'Unknown',
                    'sessions' => $sessions->count(),
                    'expected' => (int) $sessions->sum('expected_cash'),
                    'counted' => (int) $sessions->sum('counted_cash'),
                    'variance' => $variance,
                    'short' => $sessions->filter(fn ($s) => (int) $s->variance < 0)->count(),
                    'over' => $sessions->filter(fn ($s) => (int) $s->variance > 0)->count(),
                ];
            })
            ->values()
            ->sortBy('variance')
            ->values()
            ->all();

        return [
            'columns' => [
                ['key' => 'cashier', 'label' => 'Cashier'],
                ['key' => 'sessions', 'label' => 'Sessions', 'align' => 'right'],
                ['key' => 'expected', 'label' => 'Expected', 'align' => 'right', 'format' => 'money'],
                ['key' => 'counted', 'label' => 'Counted', 'align' => 'right', 'format' => 'money'],
                ['key' => 'variance', 'label' => 'Variance', 'align' => 'right', 'format' => 'money'],
                ['key' => 'short', 'label' => 'Short', 'align' => 'right'],
                ['key' => 'over', 'label' => 'Over', 'align' => 'right'],
            ],
            'rows' => $rows,
            'totals' => [
                'cashiers' => count($rows),
                'sessions' => array_sum(array_column($rows, 'sessions')),
                'expected' => array_sum(array_column($rows, 'expected')),
                'counted' => array_sum(array_column($rows, 'counted')),
                'variance' => array_sum(array_column($rows, 'variance')),
            ],
        ];
    }

    /** One concise row for each register shift, including unclosed shifts. */
    protected function shiftClosing(array $f): array
    {
        $sessions = RegisterSession::with('cashier')
            ->where('status', '!=', RegisterSession::STATUS_PENDING)
            ->tap(fn ($q) => $this->forBranch($q, $f))
            ->when($f['cashier_id'] ?? null, fn ($q, $cashier) => $q->where('cashier_id', $cashier))
            ->when($f['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->whereBetween('business_date', [$f['from'], $f['to']])
            ->orderByDesc('business_date')
            ->orderByDesc('id')
            ->get();

        $ids = $sessions->pluck('id');
        $orderStats = $ids->isEmpty()
            ? collect()
            : Order::whereIn('register_session_id', $ids)
                ->where('status', Order::STATUS_COMPLETED)
                ->selectRaw('register_session_id, COUNT(*) as orders, SUM(total) as sales')
                ->groupBy('register_session_id')
                ->get()
                ->keyBy('register_session_id');

        $rows = $sessions->map(function (RegisterSession $session) use ($orderStats) {
            $stats = $orderStats->get($session->id);

            return [
                'shift' => '#'.$session->id,
                'date' => optional($session->business_date)->toDateString(),
                'cashier' => $session->cashier?->name ?? 'Unknown',
                'orders' => (int) ($stats?->orders ?? 0),
                'sales' => (int) ($stats?->sales ?? 0),
                'expected_cash' => $session->expected_cash === null ? null : (int) $session->expected_cash,
                'counted_cash' => $session->counted_cash === null ? null : (int) $session->counted_cash,
                'variance' => $session->variance === null ? null : (int) $session->variance,
                'status' => str_replace('_', ' ', ucfirst((string) $session->status)),
            ];
        })->all();

        return [
            'columns' => [
                ['key' => 'shift', 'label' => 'Shift'],
                ['key' => 'date', 'label' => 'Date'],
                ['key' => 'cashier', 'label' => 'Cashier'],
                ['key' => 'orders', 'label' => 'Orders', 'align' => 'right'],
                ['key' => 'sales', 'label' => 'Sales', 'align' => 'right', 'format' => 'money'],
                ['key' => 'expected_cash', 'label' => 'Expected cash', 'align' => 'right', 'format' => 'money'],
                ['key' => 'counted_cash', 'label' => 'Counted cash', 'align' => 'right', 'format' => 'money'],
                ['key' => 'variance', 'label' => 'Variance', 'align' => 'right', 'format' => 'money'],
                ['key' => 'status', 'label' => 'Status'],
            ],
            'rows' => $rows,
            'totals' => [
                'shifts' => count($rows),
                'closed_shifts' => collect($rows)->where('status', 'Closed')->count(),
                'orders' => array_sum(array_column($rows, 'orders')),
                'sales' => array_sum(array_column($rows, 'sales')),
                'expected_cash' => array_sum(array_map(fn ($v) => (int) ($v ?? 0), array_column($rows, 'expected_cash'))),
                'counted_cash' => array_sum(array_map(fn ($v) => (int) ($v ?? 0), array_column($rows, 'counted_cash'))),
                'variance' => array_sum(array_map(fn ($v) => (int) ($v ?? 0), array_column($rows, 'variance'))),
            ],
        ];
    }

    /** Payments grouped by tender, with cash drawer and change visibility. */
    protected function tenderReconciliation(array $f): array
    {
        $orderIds = $this->completedOrders($f)->pluck('id');
        $payments = $orderIds->isEmpty()
            ? collect()
            : Payment::with('paymentMethod')->whereIn('order_id', $orderIds)->get();

        $cashAmount = 0;
        $rows = $payments->groupBy(function (Payment $payment) {
            return $payment->paymentMethod?->id ?? 'unknown';
        })->map(function (Collection $group) use (&$cashAmount) {
            $method = $group->first()->paymentMethod;
            $amount = (int) $group->sum('amount');
            $isDrawer = (bool) ($method?->opens_drawer ?? false);
            if ($isDrawer) {
                $cashAmount += $amount;
            }

            return [
                'tender' => $method?->name ?? 'Unknown',
                'payments' => $group->count(),
                'amount' => $amount,
                'tax' => (int) $group->sum('tax_attributed'),
                'tendered' => (int) $group->sum('tendered'),
                'change' => (int) $group->sum('change'),
                'drawer' => $isDrawer ? 'Cash drawer' : 'Non-cash',
            ];
        })->sortByDesc('amount')->values()->all();

        $amount = array_sum(array_column($rows, 'amount'));

        return [
            'columns' => [
                ['key' => 'tender', 'label' => 'Tender'],
                ['key' => 'payments', 'label' => 'Payments', 'align' => 'right'],
                ['key' => 'amount', 'label' => 'Amount', 'align' => 'right', 'format' => 'money'],
                ['key' => 'tax', 'label' => 'Tax', 'align' => 'right', 'format' => 'money'],
                ['key' => 'tendered', 'label' => 'Tendered', 'align' => 'right', 'format' => 'money'],
                ['key' => 'change', 'label' => 'Change', 'align' => 'right', 'format' => 'money'],
                ['key' => 'drawer', 'label' => 'Destination'],
            ],
            'rows' => $rows,
            'totals' => [
                'payments' => array_sum(array_column($rows, 'payments')),
                'amount' => $amount,
                'tax' => array_sum(array_column($rows, 'tax')),
                'tendered' => array_sum(array_column($rows, 'tendered')),
                'change' => array_sum(array_column($rows, 'change')),
                'cash_amount' => $cashAmount,
                'non_cash_amount' => $amount - $cashAmount,
            ],
        ];
    }

    /** Taxable sales and calculated tax, grouped by the tax snapshot on lines. */
    protected function taxSummary(array $f): array
    {
        $orderIds = $this->completedOrders($f)->pluck('id');
        $items = $orderIds->isEmpty()
            ? collect()
            : OrderItem::whereIn('order_id', $orderIds)
                ->where('is_voided', false)
                ->get(['order_id', 'tax_rate', 'tax_inclusive', 'line_total']);

        $groups = [];
        foreach ($items as $item) {
            $rate = (float) ($item->tax_rate ?? 0);
            $groupKey = number_format($rate, 4, '.', '');
            $gross = (int) ($item->line_total ?? 0);

            if ((bool) $item->tax_inclusive && $rate > 0) {
                $tax = (int) round($gross - ($gross / (1 + ($rate / 100))));
                $taxable = $gross - $tax;
                $total = $gross;
            } else {
                $tax = (int) round($gross * ($rate / 100));
                $taxable = $gross;
                $total = $gross + $tax;
            }

            if (! isset($groups[$groupKey])) {
                $groups[$groupKey] = [
                    'tax_rate' => $rate,
                    'orders' => [],
                    'taxable_sales' => 0,
                    'tax' => 0,
                    'total_sales' => 0,
                ];
            }

            $groups[$groupKey]['orders'][$item->order_id] = true;
            $groups[$groupKey]['taxable_sales'] += $taxable;
            $groups[$groupKey]['tax'] += $tax;
            $groups[$groupKey]['total_sales'] += $total;
        }

        $rows = collect($groups)->map(function (array $group) {
            return [
                'tax_rate' => $group['tax_rate'],
                'orders' => count($group['orders']),
                'taxable_sales' => $group['taxable_sales'],
                'tax' => $group['tax'],
                'total_sales' => $group['total_sales'],
            ];
        })->sortBy('tax_rate')->values()->all();

        return [
            'columns' => [
                ['key' => 'tax_rate', 'label' => 'Tax rate', 'align' => 'right', 'format' => 'percent'],
                ['key' => 'orders', 'label' => 'Orders', 'align' => 'right'],
                ['key' => 'taxable_sales', 'label' => 'Taxable sales', 'align' => 'right', 'format' => 'money'],
                ['key' => 'tax', 'label' => 'Tax', 'align' => 'right', 'format' => 'money'],
                ['key' => 'total_sales', 'label' => 'Sales incl. tax', 'align' => 'right', 'format' => 'money'],
            ],
            'rows' => $rows,
            'totals' => [
                'orders' => count($orderIds),
                'taxable_sales' => array_sum(array_column($rows, 'taxable_sales')),
                'tax' => array_sum(array_column($rows, 'tax')),
                'total_sales' => array_sum(array_column($rows, 'total_sales')),
            ],
        ];
    }

    /** Expenses by category, split into paid, unpaid and cash amounts. */
    protected function expenseSummary(array $f): array
    {
        $expenses = Expense::with('category')
            ->tap(fn ($q) => $this->forBranch($q, $f))
            ->whereBetween('business_date', [$f['from'], $f['to']])
            ->get();

        $rows = $expenses->groupBy(fn (Expense $expense) => $expense->category?->name ?? 'Uncategorised')
            ->map(function (Collection $group, string $category) {
                return [
                    'category' => $category,
                    'entries' => $group->count(),
                    'total' => (int) $group->sum('amount'),
                    'paid' => (int) $group->filter(fn (Expense $expense) => $expense->isPaid())->sum('amount'),
                    'unpaid' => (int) $group->filter(fn (Expense $expense) => $expense->isUnpaid())->sum('amount'),
                    'cash' => (int) $group->filter(fn (Expense $expense) => $expense->payment_method === 'cash')->sum('amount'),
                ];
            })
            ->sortByDesc('total')
            ->values()
            ->all();

        return [
            'columns' => [
                ['key' => 'category', 'label' => 'Category'],
                ['key' => 'entries', 'label' => 'Entries', 'align' => 'right'],
                ['key' => 'total', 'label' => 'Total', 'align' => 'right', 'format' => 'money'],
                ['key' => 'paid', 'label' => 'Paid', 'align' => 'right', 'format' => 'money'],
                ['key' => 'unpaid', 'label' => 'Unpaid', 'align' => 'right', 'format' => 'money'],
                ['key' => 'cash', 'label' => 'Cash', 'align' => 'right', 'format' => 'money'],
            ],
            'rows' => $rows,
            'totals' => [
                'entries' => array_sum(array_column($rows, 'entries')),
                'total' => array_sum(array_column($rows, 'total')),
                'paid' => array_sum(array_column($rows, 'paid')),
                'unpaid' => array_sum(array_column($rows, 'unpaid')),
                'cash' => array_sum(array_column($rows, 'cash')),
            ],
        ];
    }

    /** One row per staff role so cashier and waiter performance are comparable. */
    protected function staffPerformance(array $f): array
    {
        $orders = $this->completedOrders($f)
            ->with(['cashier:id,name', 'waiter:id,name'])
            ->get(['id', 'cashier_id', 'waiter_id', 'total', 'discount_total']);

        $groups = [];
        foreach ($orders as $order) {
            foreach ([['Cashier', $order->cashier], ['Waiter', $order->waiter]] as [$role, $person]) {
                if (! $person) {
                    continue;
                }

                if ($role === 'Cashier' && ($f['cashier_id'] ?? null) && (int) $person->id !== (int) $f['cashier_id']) {
                    continue;
                }
                if ($role === 'Waiter' && ($f['waiter_id'] ?? null) && (int) $person->id !== (int) $f['waiter_id']) {
                    continue;
                }

                $groupKey = $role.'-'.$person->id;
                if (! isset($groups[$groupKey])) {
                    $groups[$groupKey] = [
                        'role' => $role,
                        'staff' => $person->name,
                        'orders' => 0,
                        'sales' => 0,
                        'discounts' => 0,
                    ];
                }

                $groups[$groupKey]['orders']++;
                $groups[$groupKey]['sales'] += (int) $order->total;
                $groups[$groupKey]['discounts'] += (int) $order->discount_total;
            }
        }

        $rows = collect($groups)->map(function (array $row) {
            $row['average_order'] = $row['orders'] > 0 ? (int) round($row['sales'] / $row['orders']) : 0;

            return $row;
        })->sortByDesc('sales')->values()->all();

        return [
            'columns' => [
                ['key' => 'role', 'label' => 'Role'],
                ['key' => 'staff', 'label' => 'Staff'],
                ['key' => 'orders', 'label' => 'Orders', 'align' => 'right'],
                ['key' => 'sales', 'label' => 'Sales', 'align' => 'right', 'format' => 'money'],
                ['key' => 'average_order', 'label' => 'Avg order', 'align' => 'right', 'format' => 'money'],
                ['key' => 'discounts', 'label' => 'Discounts', 'align' => 'right', 'format' => 'money'],
            ],
            'rows' => $rows,
            'totals' => [
                'staff' => count($rows),
                'orders' => array_sum(array_column($rows, 'orders')),
                'sales' => array_sum(array_column($rows, 'sales')),
                'discounts' => array_sum(array_column($rows, 'discounts')),
            ],
        ];
    }

    /** First vs latest landed cost per item/supplier over the range. */
    protected function supplierDrift(array $f): array
    {
        $names = Supplier::pluck('name', 'id');

        $rows = GoodsReceiptLine::with(['goodsReceipt', 'inventoryItem', 'unit'])
            ->whereHas('goodsReceipt', function ($q) use ($f) {
                $q->whereBetween('received_at', [$f['from'], $f['to']]);
                $this->forBranch($q, $f);
            })
            ->get()
            ->sortBy(fn ($l) => optional($l->goodsReceipt->received_at)->toDateString().str_pad((string) $l->id, 10, '0', STR_PAD_LEFT))
            ->groupBy(fn ($l) => $l->inventory_item_id.'-'.$l->goodsReceipt->supplier_id)
            ->map(function (Collection $group) use ($names) {
                $first = $group->first();
                $last = $group->last();
                $a = (float) $first->unit_cost_base;
                $b = (float) $last->unit_cost_base;

                $perUnit = (float) $last->quantity > 0
                    ? (float) $last->quantity_base / (float) $last->quantity
                    : 1.0;

                return [
                    'item' => $first->inventoryItem?->name,
                    'supplier' => $names[$first->goodsReceipt->supplier_id] ?? 'Unknown',
                    'receipts' => $group->count(),
                    'unit' => $last->unit?->code ?? '',
                    'first_cost' => (int) round($a * $perUnit),
                    'last_cost' => (int) round($b * $perUnit),
                    'change_pct' => $a > 0 ? round(($b - $a) / $a * 100, 2) : null,
                ];
            })
            ->values()
            ->sortByDesc(fn ($r) => $r['change_pct'] ?? -INF)
            ->values()
            ->all();

        return [
            'columns' => [
                ['key' => 'item', 'label' => 'Item'],
                ['key' => 'supplier', 'label' => 'Supplier'],
                ['key' => 'receipts', 'label' => 'Receipts', 'align' => 'right'],
                ['key' => 'unit', 'label' => 'Per'],
                ['key' => 'first_cost', 'label' => 'First cost', 'align' => 'right', 'format' => 'money'],
                ['key' => 'last_cost', 'label' => 'Latest cost', 'align' => 'right', 'format' => 'money'],
                ['key' => 'change_pct', 'label' => 'Change', 'align' => 'right', 'format' => 'percent'],
            ],
            'rows' => $rows,
            'totals' => [
                'items' => count($rows),
                'receipts' => array_sum(array_column($rows, 'receipts')),
                'changed_items' => count(array_filter($rows, fn ($row) => ($row['change_pct'] ?? 0) != 0)),
            ],
        ];
    }

    /** What was thrown away, grouped by reason code. */
    protected function wastageByReason(array $f): array
    {
        $rows = StockMovement::where('type', StockMovement::TYPE_WASTAGE)
            ->tap(fn ($q) => $this->forBranch($q, $f))
            ->whereBetween('business_date', [$f['from'], $f['to']])
            ->selectRaw('reason_code, COUNT(*) as entries, SUM(ABS(value)) as value')
            ->groupBy('reason_code')
            ->get()
            ->map(fn ($r) => [
                'reason' => $r->reason_code ?: 'unspecified',
                'entries' => (int) $r->entries,
                'value' => (int) $r->value,
            ])
            ->sortByDesc('value')
            ->values()
            ->all();

        return [
            'columns' => [
                ['key' => 'reason', 'label' => 'Reason'],
                ['key' => 'entries', 'label' => 'Entries', 'align' => 'right'],
                ['key' => 'value', 'label' => 'Value', 'align' => 'right', 'format' => 'money'],
            ],
            'rows' => $rows,
            'totals' => ['value' => array_sum(array_column($rows, 'value'))],
        ];
    }

    /**
     * Labour as a share of sales — the number that says whether the rota is
     * affordable. Payroll is apportioned to the days of its period so a monthly
     * run can be compared against any range.
     */
    protected function payrollVsSales(array $f): array
    {
        $runs = PayrollRun::whereIn('status', [PayrollRun::STATUS_POSTED, PayrollRun::STATUS_PAID])
            ->tap(fn ($q) => $this->forBranch($q, $f))
            ->where('period_start', '<=', $f['to'])
            ->where('period_end', '>=', $f['from'])
            ->get();

        $payroll = 0;
        foreach ($runs as $run) {
            $days = max(1, $run->period_start->diffInDays($run->period_end) + 1);
            $overlapStart = max($run->period_start->toDateString(), $f['from']);
            $overlapEnd = min($run->period_end->toDateString(), $f['to']);
            $overlap = max(0, \Carbon\CarbonImmutable::parse($overlapStart)->diffInDays(\Carbon\CarbonImmutable::parse($overlapEnd)) + 1);
            $payroll += (int) round((int) $run->gross_total * ($overlap / $days));
        }

        $sales = (int) $this->completedOrders($f)->sum('total');
        $hours = round((float) Attendance::tap(fn ($q) => $this->forBranch($q, $f))
            ->whereBetween('business_date', [$f['from'], $f['to']])
            ->sum('hours_worked'), 2);

        $rows = [[
            'period' => $f['from'].' → '.$f['to'],
            'sales' => $sales,
            'payroll' => $payroll,
            'hours' => $hours,
            'payroll_pct' => $sales > 0 ? round($payroll / $sales * 100, 2) : null,
            'sales_per_hour' => $hours > 0 ? (int) round($sales / $hours) : 0,
        ]];

        return [
            'columns' => [
                ['key' => 'period', 'label' => 'Period'],
                ['key' => 'sales', 'label' => 'Sales', 'align' => 'right', 'format' => 'money'],
                ['key' => 'payroll', 'label' => 'Payroll', 'align' => 'right', 'format' => 'money'],
                ['key' => 'hours', 'label' => 'Hours worked', 'align' => 'right'],
                ['key' => 'sales_per_hour', 'label' => 'Sales / hour', 'align' => 'right', 'format' => 'money'],
                ['key' => 'payroll_pct', 'label' => 'Payroll %', 'align' => 'right', 'format' => 'percent'],
            ],
            'rows' => $rows,
            'totals' => [
                'sales' => $sales,
                'payroll' => $payroll,
                'hours' => $hours,
                'sales_per_hour' => $rows[0]['sales_per_hour'],
                'payroll_pct' => $rows[0]['payroll_pct'],
            ],
        ];
    }

    /** Sales, less food cost, payroll and expenses. */
    protected function profitAndLoss(array $f): array
    {
        $orders = $this->completedOrders($f)->get(['subtotal', 'discount_total', 'tax_total', 'total']);

        $netSales = (int) $orders->sum(fn ($o) => (int) $o->subtotal - (int) $o->discount_total);
        $tax = (int) $orders->sum('tax_total');

        $cogs = (int) StockMovement::where('type', StockMovement::TYPE_SALE)
            ->tap(fn ($q) => $this->forBranch($q, $f))
            ->whereBetween('business_date', [$f['from'], $f['to']])
            ->sum(DB::raw('ABS(value)'));

        $wastage = (int) StockMovement::where('type', StockMovement::TYPE_WASTAGE)
            ->tap(fn ($q) => $this->forBranch($q, $f))
            ->whereBetween('business_date', [$f['from'], $f['to']])
            ->sum(DB::raw('ABS(value)'));

        $payrollRow = $this->payrollVsSales($f)['rows'][0] ?? ['payroll' => 0];
        $payroll = (int) $payrollRow['payroll'];

        $expenses = (int) Expense::tap(fn ($q) => $this->forBranch($q, $f))
            ->whereBetween('business_date', [$f['from'], $f['to']])
            ->sum('amount');

        $grossProfit = $netSales - $cogs;
        $netProfit = $grossProfit - $wastage - $payroll - $expenses;

        $line = fn (string $label, int $amount, bool $isCost = true) => [
            'line' => $label,
            'amount' => $amount,
            'pct_of_sales' => $netSales > 0 ? round($amount / $netSales * 100, 2) : null,
            'kind' => $isCost ? 'cost' : 'total',
        ];

        $rows = [
            $line('Net sales', $netSales, false),
            $line('Cost of goods sold', $cogs),
            $line('Gross profit', $grossProfit, false),
            $line('Wastage', $wastage),
            $line('Payroll', $payroll),
            $line('Operating expenses', $expenses),
            $line('Net profit', $netProfit, false),
        ];

        return [
            'columns' => [
                ['key' => 'line', 'label' => 'Line'],
                ['key' => 'amount', 'label' => 'Amount', 'align' => 'right', 'format' => 'money'],
                ['key' => 'pct_of_sales', 'label' => '% of sales', 'align' => 'right', 'format' => 'percent'],
            ],
            'rows' => $rows,
            'totals' => [
                'net_sales' => $netSales,
                'tax_collected' => $tax,
                'gross_profit' => $grossProfit,
                'net_profit' => $netProfit,
            ],
        ];
    }
}