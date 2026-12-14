<?php

namespace App\Http\Controllers\Api\V1\Reports;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Combo;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemModifier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** Menu sales, profitability, modifiers and trends from completed orders. */
class MenuReportController extends Controller
{
    private const TABS = ['performance', 'categories', 'profitability', 'modifiers', 'combos', 'trends'];

    public function index(Request $request): JsonResponse
    {
        $tab = in_array($request->query('tab', 'performance'), self::TABS, true)
            ? (string) $request->query('tab', 'performance')
            : 'performance';
        $from = $this->date($request->query('from'), now()->startOfMonth());
        $to = $this->date($request->query('to'), now());

        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }

        $result = match ($tab) {
            'categories' => $this->categoryPerformance($request, $from, $to),
            'profitability' => $this->profitability($request, $from, $to),
            'modifiers' => $this->modifiers($request, $from, $to),
            'combos' => $this->combos($request, $from, $to),
            'trends' => $this->trends($request, $from, $to),
            default => $this->performance($request, $from, $to),
        };

        return response()->json([
            'data' => $result['rows'],
            'meta' => [
                'tab' => $tab,
                'from' => $from,
                'to' => $to,
                'kpis' => $result['kpis'],
                'options' => $this->options(),
                'engineering' => $result['engineering'] ?? null,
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

    /** @return array<string, mixed> */
    protected function options(): array
    {
        return [
            'categories' => Category::query()->where('is_active', true)->orderBy('name')->get(['id', 'name'])
                ->map(fn (Category $category) => ['value' => $category->id, 'label' => $category->name])->values(),
            'menu_items' => MenuItem::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'sku'])
                ->map(fn (MenuItem $item) => [
                    'value' => $item->id,
                    'label' => $item->name.($item->sku ? " ({$item->sku})" : ''),
                ])->values(),
            'combos' => Combo::query()->orderBy('name')->get(['id', 'name', 'code'])
                ->map(fn (Combo $combo) => [
                    'value' => $combo->id,
                    'label' => $combo->name.($combo->code ? " ({$combo->code})" : ''),
                ])->values(),
            'order_types' => [
                ['value' => Order::TYPE_DINE_IN, 'label' => 'Dine in'],
                ['value' => Order::TYPE_TAKEAWAY, 'label' => 'Takeaway'],
                ['value' => Order::TYPE_DELIVERY, 'label' => 'Delivery'],
                ['value' => Order::TYPE_SELF_ORDER, 'label' => 'Self order'],
                ['value' => Order::TYPE_AGGREGATOR, 'label' => 'Aggregator'],
            ],
            'trend_periods' => [
                ['value' => 'daily', 'label' => 'Daily'],
                ['value' => 'weekly', 'label' => 'Weekly'],
                ['value' => 'monthly', 'label' => 'Monthly'],
            ],
        ];
    }

    /** @return Collection<int, OrderItem> */
    protected function lines(Request $request, string $from, string $to): Collection
    {
        $query = OrderItem::query()
            ->with(['order:id,order_type,register_session_id,subtotal,discount_total,completed_at', 'menuItem.category:id,name', 'modifiers'])
            ->where('is_voided', false)
            ->whereHas('order', function (Builder $order) use ($request, $from, $to) {
                $order->where('status', Order::STATUS_COMPLETED)
                    ->whereBetween('completed_at', [$from.' 00:00:00', $to.' 23:59:59']);

                if ($orderType = trim((string) $request->query('order_type'))) {
                    $order->where('order_type', $orderType);
                }
            });

        if ($categoryId = $request->query('category_id')) {
            $query->whereHas('menuItem', fn (Builder $item) => $item->where('category_id', $categoryId));
        }
        if ($menuItemId = $request->query('menu_item_id')) {
            $query->where('menu_item_id', $menuItemId);
        }
        if ($term = trim((string) $request->query('q'))) {
            $like = "%{$term}%";
            $query->where(fn (Builder $line) => $line
                ->where('name', 'like', $like)
                ->orWhereHas('menuItem', fn (Builder $item) => $item
                    ->where('name', 'like', $like)
                    ->orWhere('sku', 'like', $like)));
        }

        return $query->get();
    }

    protected function lineRevenue(OrderItem $line): int
    {
        $revenue = (int) $line->line_total;
        $subtotal = (int) ($line->order?->subtotal ?? 0);
        $orderDiscount = (int) ($line->order?->discount_total ?? 0);

        if ($subtotal > 0 && $orderDiscount > 0) {
            $revenue -= (int) round($orderDiscount * $revenue / $subtotal);
        }

        return max(0, $revenue);
    }

    protected function lineCost(OrderItem $line): int
    {
        return $line->costOfSale();
    }
    protected function costed(Collection $lines): array
    {
        $revenue = 0;
        $costedRevenue = 0;
        $foodCost = 0;

        foreach ($lines as $line) {
            $lineRevenue = $this->lineRevenue($line);
            $lineCost = $this->lineCost($line);
            $revenue += $lineRevenue;

            if ($lineCost > 0) {
                $costedRevenue += $lineRevenue;
                $foodCost += $lineCost;
            }
        }

        $known = $foodCost > 0;
        $profit = $costedRevenue - $foodCost;

        return [
            'revenue' => $revenue,
            'costed_revenue' => $costedRevenue,
            'food_cost' => $foodCost,
            'gross_profit' => $known ? $profit : null,
            'margin' => $known && $costedRevenue > 0 ? round($profit / $costedRevenue * 100, 2) : null,
            'uncosted_revenue' => $revenue - $costedRevenue,
        ];
    }

    /** @return Collection<int, array<string, mixed>> */
    protected function itemRows(Collection $lines): Collection
    {
        $totalRevenue = (int) $lines->sum(fn (OrderItem $line) => $this->lineRevenue($line));

        return $lines
            ->groupBy(fn (OrderItem $line) => $line->menu_item_id ?: 'snapshot:'.mb_strtolower($line->name))
            ->map(function (Collection $itemLines, string|int $key) use ($totalRevenue): array {
                /** @var OrderItem $first */
                $first = $itemLines->first();
                $quantity = (int) $itemLines->sum('quantity');
                $costed = $this->costed($itemLines);
                $revenue = $costed['revenue'];
                $foodCost = $costed['food_cost'];
                $known = $costed['margin'] !== null;

                return [
                    'id' => (string) $key,
                    'menu_item_id' => $first->menu_item_id,
                    'menu_item' => $first->menuItem?->name ?: $first->name,
                    'sku' => $first->menuItem?->sku,
                    'category_id' => $first->menuItem?->category_id,
                    'category' => $first->menuItem?->category?->name ?: 'Uncategorised',
                    'quantity_sold' => $quantity,
                    'orders' => $itemLines->pluck('order_id')->unique()->count(),
                    'revenue' => $revenue,
                    'average_price' => $quantity > 0 ? (int) round($revenue / $quantity) : 0,
                    'sales_percent' => $totalRevenue > 0 ? round($revenue / $totalRevenue * 100, 2) : 0,
                    'cost_known' => $known,
                    'recipe_cost' => $known && $quantity > 0 ? (int) round($foodCost / $quantity) : null,
                    'food_cost' => $foodCost,
                    'gross_profit' => $costed['gross_profit'],
                    'margin' => $costed['margin'],
                    'uncosted_revenue' => $costed['uncosted_revenue'],
                ];
            })->values();
    }

    /** @return array{rows: Collection, kpis: array<string, mixed>, engineering: array<string, mixed>} */
    protected function performance(Request $request, string $from, string $to): array
    {
        $lines = $this->lines($request, $from, $to);
        $rows = $this->itemRows($lines);
        $popularityThreshold = round((float) $rows->avg('quantity_sold'), 2);
        $marginThreshold = round((float) $rows->where('cost_known', true)->avg('margin'), 2);

        $rows = $rows->map(function (array $row) use ($popularityThreshold, $marginThreshold): array {
            $popular = $row['quantity_sold'] >= $popularityThreshold;
            $profitable = $row['margin'] !== null && $row['margin'] >= $marginThreshold;
            $row['engineering'] = match (true) {
                ! $row['cost_known'] => 'no_recipe',
                $popular && $profitable => 'star',
                $popular => 'plowhorse',
                $profitable => 'puzzle',
                default => 'dog',
            };

            return $row;
        })->sortByDesc('revenue')->values();
        $top = $rows->sortByDesc('quantity_sold')->first();
        $menuCountQuery = MenuItem::query()->where('is_active', true);
        if ($categoryId = $request->query('category_id')) {
            $menuCountQuery->where('category_id', $categoryId);
        }
        if ($menuItemId = $request->query('menu_item_id')) {
            $menuCountQuery->whereKey($menuItemId);
        }

        return [
            'rows' => $rows,
            'kpis' => [
                'total_menu_items' => $menuCountQuery->count(),
                'items_sold' => $rows->count(),
                'quantity_sold' => (int) $rows->sum('quantity_sold'),
                'revenue' => (int) $rows->sum('revenue'),
                'top_item' => $top['menu_item'] ?? '—',
                'top_item_quantity' => $top['quantity_sold'] ?? 0,
            ],
            'engineering' => [
                'popularity_threshold' => $popularityThreshold,
                'margin_threshold' => $marginThreshold,
                'counts' => [
                    'star' => $rows->where('engineering', 'star')->count(),
                    'plowhorse' => $rows->where('engineering', 'plowhorse')->count(),
                    'puzzle' => $rows->where('engineering', 'puzzle')->count(),
                    'dog' => $rows->where('engineering', 'dog')->count(),
                    'no_recipe' => $rows->where('engineering', 'no_recipe')->count(),
                ],
            ],
        ];
    }

    /** @return array{rows: Collection, kpis: array<string, mixed>} */
    protected function categoryPerformance(Request $request, string $from, string $to): array
    {
        $lines = $this->lines($request, $from, $to);
        $totalRevenue = (int) $lines->sum(fn (OrderItem $line) => $this->lineRevenue($line));
        $rows = $lines->groupBy(fn (OrderItem $line) => $line->menuItem?->category_id ?: 'uncategorised')
            ->map(function (Collection $categoryLines, string|int $key) use ($totalRevenue): array {
                /** @var OrderItem $first */
                $first = $categoryLines->first();
                $costed = $this->costed($categoryLines);
                $revenue = $costed['revenue'];

                return [
                    'id' => (string) $key,
                    'category_id' => is_numeric($key) ? (int) $key : null,
                    'category' => $first->menuItem?->category?->name ?: 'Uncategorised',
                    'items' => $categoryLines
                        ->map(fn (OrderItem $line) => $line->menu_item_id ?: 'snapshot:'.mb_strtolower($line->name))
                        ->unique()->count(),
                    'quantity_sold' => (int) $categoryLines->sum('quantity'),
                    'orders' => $categoryLines->pluck('order_id')->unique()->count(),
                    'revenue' => $revenue,
                    'revenue_percent' => $totalRevenue > 0 ? round($revenue / $totalRevenue * 100, 2) : 0,
                    'food_cost' => $costed['food_cost'],
                    'gross_profit' => $costed['gross_profit'],
                    'margin' => $costed['margin'],
                    'uncosted_revenue' => $costed['uncosted_revenue'],
                ];
            })->sortByDesc('revenue')->values();
        $top = $rows->first();

        return [
            'rows' => $rows,
            'kpis' => [
                'categories' => $rows->count(),
                'items' => (int) $rows->sum('items'),
                'quantity_sold' => (int) $rows->sum('quantity_sold'),
                'revenue' => (int) $rows->sum('revenue'),
                'top_category' => $top['category'] ?? '—',
            ],
        ];
    }

    /** @return array{rows: Collection, kpis: array<string, mixed>} */
    protected function profitability(Request $request, string $from, string $to): array
    {
        $lines = $this->lines($request, $from, $to);
        $rows = $this->itemRows($lines)->sortByDesc('gross_profit')->values();
        // The overall margin is over what could be costed; the rest is shown
        // as uncosted revenue, not folded in as if it cost nothing.
        $costed = $this->costed($lines);
        $revenue = $costed['revenue'];
        $foodCost = $costed['food_cost'];
        $best = $rows->where('cost_known', true)->sortByDesc('margin')->first();

        return [
            'rows' => $rows,
            'kpis' => [
                'items' => $rows->count(),
                'revenue' => $revenue,
                'food_cost' => $foodCost,
                'gross_profit' => (int) ($costed['gross_profit'] ?? 0),
                'margin' => $costed['margin'] ?? 0,
                'best_margin_item' => $best['menu_item'] ?? '—',
                'uncosted_items' => $rows->where('cost_known', false)->count(),
                'uncosted_revenue' => $costed['uncosted_revenue'],
            ],
        ];
    }

    /** @return array{rows: Collection, kpis: array<string, mixed>} */
    protected function modifiers(Request $request, string $from, string $to): array
    {
        $query = OrderItemModifier::query()
            ->with(['modifier.group:id,name', 'orderItem.menuItem:id,name,category_id', 'orderItem.order:id,order_type,register_session_id,completed_at,status'])
            ->whereHas('orderItem', function (Builder $item) use ($request) {
                $item->where('is_voided', false);
                if ($menuItemId = $request->query('menu_item_id')) {
                    $item->where('menu_item_id', $menuItemId);
                }
                if ($categoryId = $request->query('category_id')) {
                    $item->whereHas('menuItem', fn (Builder $menuItem) => $menuItem->where('category_id', $categoryId));
                }
            })
            ->whereHas('orderItem.order', function (Builder $order) use ($request, $from, $to) {
                $order->where('status', Order::STATUS_COMPLETED)
                    ->whereBetween('completed_at', [$from.' 00:00:00', $to.' 23:59:59']);
                if ($orderType = trim((string) $request->query('order_type'))) {
                    $order->where('order_type', $orderType);
                }
            });

        if ($term = trim((string) $request->query('q'))) {
            $like = "%{$term}%";
            $query->where(fn (Builder $modifier) => $modifier
                ->where('name', 'like', $like)
                ->orWhereHas('orderItem', fn (Builder $item) => $item->where('name', 'like', $like)));
        }

        $sold = $query->get();
        $rows = $sold->groupBy(fn (OrderItemModifier $modifier) => $modifier->modifier_id ?: 'snapshot:'.mb_strtolower($modifier->name))
            ->map(function (Collection $modifierRows, string|int $key): array {
                /** @var OrderItemModifier $first */
                $first = $modifierRows->first();
                $breakdown = $modifierRows
                    ->groupBy(fn (OrderItemModifier $modifier) => $modifier->orderItem?->menu_item_id ?: 'snapshot:'.mb_strtolower($modifier->orderItem?->name ?: 'Unknown'))
                    ->map(function (Collection $parentRows, string|int $parentKey): array {
                        /** @var OrderItemModifier $parentFirst */
                        $parentFirst = $parentRows->first();

                        return [
                            'id' => (string) $parentKey,
                            'menu_item_id' => $parentFirst->orderItem?->menu_item_id,
                            'menu_item' => $parentFirst->orderItem?->menuItem?->name ?: $parentFirst->orderItem?->name ?: 'Unknown',
                            'quantity_sold' => (int) $parentRows->sum(fn (OrderItemModifier $row) => $row->lineQuantity()),
                            'orders' => $parentRows->pluck('orderItem.order_id')->unique()->count(),
                            'revenue' => (int) $parentRows->sum(fn (OrderItemModifier $row) => (int) $row->price_delta * $row->lineQuantity()),
                        ];
                    })->sortByDesc('quantity_sold')->values();
                $quantity = (int) $modifierRows->sum(fn (OrderItemModifier $row) => $row->lineQuantity());
                $revenue = (int) $modifierRows->sum(fn (OrderItemModifier $row) => (int) $row->price_delta * $row->lineQuantity());
                $cost = (int) $modifierRows->sum(fn (OrderItemModifier $row) => (int) $row->unit_cost * $row->lineQuantity());

                return [
                    'id' => (string) $key,
                    'modifier_id' => $first->modifier_id,
                    'modifier' => $first->name,
                    'group' => $first->modifier?->group?->name ?: 'Other',
                    'parent_items' => $breakdown->pluck('menu_item')->implode(', '),
                    'parent_count' => $breakdown->count(),
                    'quantity_sold' => $quantity,
                    'orders' => $modifierRows->pluck('orderItem.order_id')->unique()->count(),
                    'extra_revenue' => $revenue,
                    'food_cost' => $cost,
                    'gross_profit' => $revenue - $cost,
                    'breakdown' => $breakdown,
                ];
            })->sortByDesc('quantity_sold')->values();
        $top = $rows->first();

        return [
            'rows' => $rows,
            'kpis' => [
                'modifiers' => $rows->count(),
                'quantity_sold' => (int) $rows->sum('quantity_sold'),
                'orders' => $sold->pluck('orderItem.order_id')->unique()->count(),
                'extra_revenue' => (int) $rows->sum('extra_revenue'),
                'top_modifier' => $top['modifier'] ?? '—',
            ],
        ];
    }

    /** @return array{rows: Collection, kpis: array<string, mixed>} */
    protected function combos(Request $request, string $from, string $to): array
    {
        $query = OrderItem::query()
            ->with(['combo.category:id,name', 'menuItem:id,name', 'modifiers', 'order:id,order_type,register_session_id,subtotal,discount_total,completed_at,status'])
            ->whereNotNull('combo_id')
            ->where('is_voided', false)
            ->whereHas('order', function (Builder $order) use ($request, $from, $to) {
                $order->where('status', Order::STATUS_COMPLETED)
                    ->whereBetween('completed_at', [$from.' 00:00:00', $to.' 23:59:59']);
                if ($orderType = trim((string) $request->query('order_type'))) {
                    $order->where('order_type', $orderType);
                }
            });

        if ($comboId = $request->query('combo_id')) {
            $query->where('combo_id', $comboId);
        }
        if ($categoryId = $request->query('category_id')) {
            $query->whereHas('combo', fn (Builder $combo) => $combo->where('category_id', $categoryId));
        }
        if ($menuItemId = $request->query('menu_item_id')) {
            $query->where('menu_item_id', $menuItemId);
        }
        if ($term = trim((string) $request->query('q'))) {
            $like = "%{$term}%";
            $query->where(fn (Builder $line) => $line
                ->where('name', 'like', $like)
                ->orWhereHas('combo', fn (Builder $combo) => $combo
                    ->where('name', 'like', $like)
                    ->orWhere('code', 'like', $like))
                ->orWhereHas('menuItem', fn (Builder $item) => $item->where('name', 'like', $like)));
        }

        $sold = $query->get();
        $rows = $sold->groupBy('combo_id')->map(function (Collection $comboLines, int|string $comboId): array {
            /** @var OrderItem $first */
            $first = $comboLines->first();
            $revenue = (int) $comboLines->sum(fn (OrderItem $line) => $this->lineRevenue($line));
            $foodCost = (int) $comboLines->sum(fn (OrderItem $line) => $this->lineCost($line));
            $profit = $revenue - $foodCost;
            $saleKeys = $comboLines->pluck('combo_line_key')->filter()->unique();
            $soldCount = $saleKeys->count() ?: $comboLines->count();
            $breakdown = $comboLines
                ->groupBy(fn (OrderItem $line) => $line->menu_item_id ?: 'snapshot:'.mb_strtolower($line->name))
                ->map(function (Collection $componentLines, string|int $componentKey): array {
                    /** @var OrderItem $component */
                    $component = $componentLines->first();
                    $componentRevenue = (int) $componentLines->sum(fn (OrderItem $line) => $this->lineRevenue($line));
                    $componentCost = (int) $componentLines->sum(fn (OrderItem $line) => $this->lineCost($line));

                    return [
                        'id' => (string) $componentKey,
                        'menu_item_id' => $component->menu_item_id,
                        'component' => $component->menuItem?->name ?: $component->name,
                        'quantity' => (int) $componentLines->sum('quantity'),
                        'revenue' => $componentRevenue,
                        'food_cost' => $componentCost,
                        'gross_profit' => $componentRevenue - $componentCost,
                    ];
                })->sortByDesc('quantity')->values();

            return [
                'id' => (int) $comboId,
                'combo_id' => (int) $comboId,
                'combo' => $first->combo?->name ?: 'Deleted combo',
                'code' => $first->combo?->code,
                'category' => $first->combo?->category?->name ?: 'Uncategorised',
                'sold' => $soldCount,
                'orders' => $comboLines->pluck('order_id')->unique()->count(),
                'component_quantity' => (int) $comboLines->sum('quantity'),
                'revenue' => $revenue,
                'average_sale' => $soldCount > 0 ? (int) round($revenue / $soldCount) : 0,
                'food_cost' => $foodCost,
                'gross_profit' => $profit,
                'margin' => $revenue > 0 ? round($profit / $revenue * 100, 2) : 0,
                'components' => $breakdown->pluck('component')->implode(', '),
                'breakdown' => $breakdown,
            ];
        })->sortByDesc('revenue')->values();
        $revenue = (int) $rows->sum('revenue');
        $foodCost = (int) $rows->sum('food_cost');
        $profit = $revenue - $foodCost;
        $top = $rows->sortByDesc('sold')->first();

        return [
            'rows' => $rows,
            'kpis' => [
                'combos' => $rows->count(),
                'sold' => (int) $rows->sum('sold'),
                'revenue' => $revenue,
                'gross_profit' => $profit,
                'top_combo' => $top['combo'] ?? '—',
            ],
        ];
    }

    /** @return array{rows: Collection, kpis: array<string, mixed>} */
    protected function trends(Request $request, string $from, string $to): array
    {
        $lines = $this->lines($request, $from, $to);
        $period = in_array($request->query('trend_period'), ['daily', 'weekly', 'monthly'], true)
            ? (string) $request->query('trend_period')
            : 'daily';
        $periodKey = function (OrderItem $line) use ($period): string {
            $date = Carbon::parse($line->order?->completed_at);

            return match ($period) {
                'weekly' => $date->startOfWeek()->toDateString(),
                'monthly' => $date->format('Y-m'),
                default => $date->toDateString(),
            };
        };
        $rows = $lines->groupBy($periodKey)->map(function (Collection $periodLines, string $key): array {
            $costed = $this->costed($periodLines);

            return [
                'id' => $key,
                'period' => $key,
                'quantity_sold' => (int) $periodLines->sum('quantity'),
                'orders' => $periodLines->pluck('order_id')->unique()->count(),
                'revenue' => $costed['revenue'],
                'food_cost' => $costed['food_cost'],
                'gross_profit' => $costed['gross_profit'],
                'margin' => $costed['margin'],
                'uncosted_revenue' => $costed['uncosted_revenue'],
            ];
        })->sortBy('period')->values();
        $revenue = (int) $rows->sum('revenue');
        $profit = (int) $rows->sum('gross_profit');
        $selected = $request->query('menu_item_id')
            ? MenuItem::query()->find($request->query('menu_item_id'))?->name
            : 'All menu items';

        return [
            'rows' => $rows,
            'kpis' => [
                'item' => $selected ?: 'Deleted menu item',
                'periods' => $rows->count(),
                'quantity_sold' => (int) $rows->sum('quantity_sold'),
                'revenue' => $revenue,
                'gross_profit' => $profit,
            ],
        ];
    }
}