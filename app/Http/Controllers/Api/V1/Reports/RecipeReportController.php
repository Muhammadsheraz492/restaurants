<?php

namespace App\Http\Controllers\Api\V1\Reports;

use App\Services\BusinessDayService;
use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\InventoryItem;
use App\Models\MenuItemVariant;
use App\Models\RecipeCostHistory;
use App\Models\StockMovement;
use App\Services\RecipeCostService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Recipe cost and usage reporting.
 *
 * Recipe costs are calculated from current recipe lines and current ingredient
 * costs. Actual usage comes from sale movements written when an order consumes
 * a recipe. Ingredient history comes from the immutable stock ledger and
 * recipe history comes from append-only cost snapshots.
 */
class RecipeReportController extends Controller
{
    public function __construct(protected RecipeCostService $costs)
    {
    }

    public function index(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);
        $categoryId = $request->filled('category_id') ? (int) $request->query('category_id') : null;
        $inventoryItemId = $request->filled('inventory_item_id') ? (int) $request->query('inventory_item_id') : null;
        $search = trim((string) $request->query('q', ''));

        $variants = $this->variants($categoryId, $inventoryItemId, $search);
        $overview = $this->overviewRows($variants);
        $breakdown = $this->breakdownRows($variants, $inventoryItemId, $search);
        $usage = $this->usageRows($from, $to, $inventoryItemId, $search);
        $profitability = $overview->filter(fn (array $row) => $row['has_recipe'])->values();
        $history = $this->historyRows($from, $to, $variants, $inventoryItemId, $search);
        $costed = $profitability->filter(fn (array $row) => $row['recipe_cost'] !== null);
        $historyAvailable = Schema::hasTable('recipe_cost_histories');

        return response()->json([
            'data' => [
                'overview' => $overview->values(),
                'breakdown' => $breakdown->values(),
                'usage' => $usage->values(),
                'profitability' => $profitability,
                'history' => $history->values(),
                'options' => [
                    'categories' => Category::query()->orderBy('name')->get(['id', 'name']),
                    'inventory_items' => InventoryItem::query()
                        ->where('is_active', true)
                        ->with('baseUnit:id,code')
                        ->orderBy('name')
                        ->get(['id', 'name', 'base_unit_id']),
                ],
            ],
            'meta' => [
                'from' => $from,
                'to' => $to,
                'kpis' => [
                    'recipes' => $costed->count(),
                    'missing' => $overview->where('has_recipe', false)->count(),
                    'average_food_cost_percent' => $costed->isEmpty() ? null : round($costed->avg('food_cost_percent'), 2),
                    'average_margin' => $costed->isEmpty() ? 0 : (int) round($costed->avg('margin')),
                    'ingredient_usage_cost' => (int) $usage->sum('consumed_cost'),
                ],
                'notes' => [
                    'yield' => 'Recipes are stored per sellable variant, so one recipe is treated as one portion per sale.',
                    'history' => $historyAvailable
                        ? 'Ingredient events come from stock movements; recipe rows are recorded when recipe cost or selling price changes.'
                        : 'Recipe history is unavailable until the recipe_cost_histories migration is run. Ingredient events still come from stock movements.',
                    'history_available' => $historyAvailable,
                ],
            ],
        ]);
    }

    /** @return array{0:string,1:string} inclusive business dates */
    protected function range(Request $request): array
    {
        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'category_id' => ['nullable', 'integer'],
            'inventory_item_id' => ['nullable', 'integer'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        return [
            $validated['from'] ?? now()->startOfMonth()->toDateString(),
            $validated['to'] ?? BusinessDayService::today(),
        ];
    }

    /** @return Collection<int, MenuItemVariant> */
    protected function variants(?int $categoryId, ?int $inventoryItemId, string $search): Collection
    {
        $variants = MenuItemVariant::query()
            ->where('is_active', true)
            ->with([
                'menuItem.category',
                'recipe.lines.inventoryItem.baseUnit',
                'recipe.lines.unit',
            ])
            ->when($categoryId, fn ($query) => $query->whereHas(
                'menuItem',
                fn ($menu) => $menu->where('category_id', $categoryId),
            ))
            ->get()
            ->sortBy(fn (MenuItemVariant $variant) => [
                $variant->menuItem?->name ?? '',
                $variant->sort_order,
                $variant->name,
            ])
            ->values();

        if ($inventoryItemId) {
            $variants = $variants->filter(fn (MenuItemVariant $variant) =>
                $variant->recipe?->lines->contains(fn ($line) => (int) $line->inventory_item_id === $inventoryItemId)
            )->values();
        }

        if ($search === '') {
            return $variants;
        }

        $needle = mb_strtolower($search);

        return $variants->filter(fn (MenuItemVariant $variant) => str_contains(
            mb_strtolower(implode(' ', [
                $variant->menuItem?->name ?? '',
                $variant->name ?? '',
                $variant->sku ?? '',
                $variant->menuItem?->category?->name ?? '',
                $variant->recipe?->lines->pluck('inventoryItem.name')->implode(' ') ?? '',
            ])),
            $needle,
        ))->values();
    }

    /** @param Collection<int, MenuItemVariant> $variants */
    protected function overviewRows(Collection $variants): Collection
    {
        return $variants->map(function (MenuItemVariant $variant): array {
            $recipe = $variant->recipe;
            $hasRecipe = $recipe !== null && $recipe->lines->isNotEmpty();
            $price = $variant->price->paisa;
            $cost = $hasRecipe ? $this->costs->costForVariant($variant) : null;

            return $this->recipeRow($variant, $cost, $price, $hasRecipe);
        });
    }

    /** @param Collection<int, MenuItemVariant> $variants */
    protected function breakdownRows(Collection $variants, ?int $inventoryItemId, string $search): Collection
    {
        return $variants->flatMap(function (MenuItemVariant $variant) use ($inventoryItemId, $search): array {
            if (! $variant->recipe || $variant->recipe->lines->isEmpty()) {
                return [];
            }

            return $variant->recipe->lines
                ->filter(function ($line) use ($inventoryItemId, $search): bool {
                    if ($inventoryItemId && (int) $line->inventory_item_id !== $inventoryItemId) {
                        return false;
                    }

                    return $search === '' || str_contains(
                        mb_strtolower($line->inventoryItem?->name ?? ''),
                        mb_strtolower($search),
                    );
                })
                ->map(function ($line) use ($variant): array {
                    $unitCost = (float) ($line->inventoryItem?->cost_per_base_unit ?? 0);
                    $wasteMultiplier = 1 + ((float) $line->waste_pct / 100);

                    return [
                        'id' => $variant->id.'-'.$line->id,
                        'recipe_id' => $variant->recipe->id,
                        'variant_id' => $variant->id,
                        'menu_item' => $variant->menuItem?->name,
                        'variant' => $variant->name,
                        'category' => $variant->menuItem?->category?->name,
                        'ingredient' => $line->inventoryItem?->name,
                        'inventory_item_id' => $line->inventory_item_id,
                        'quantity' => (float) $line->quantity,
                        'unit' => $line->unit?->code,
                        'quantity_base' => (float) $line->quantity_base,
                        'base_unit' => $line->inventoryItem?->baseUnit?->code,
                        'waste_percent' => (float) $line->waste_pct,
                        'unit_cost' => round($unitCost, 4),
                        'line_cost' => (int) round((float) $line->quantity_base * $unitCost * $wasteMultiplier),
                    ];
                })
                ->all();
        })->values();
    }

    protected function usageRows(string $from, string $to, ?int $inventoryItemId, string $search): Collection
    {
        $movements = StockMovement::query()
            ->whereIn('type', [StockMovement::TYPE_SALE, StockMovement::TYPE_SALE_REVERSAL])
            ->whereBetween('business_date', [$from, $to])
            ->with('inventoryItem.baseUnit')
            ->when($inventoryItemId, fn ($query) => $query->where('inventory_item_id', $inventoryItemId))
            ->when($search !== '', fn ($query) => $query->whereHas(
                'inventoryItem',
                fn ($item) => $item->where('name', 'like', '%'.$search.'%'),
            ))
            ->get();

        return $movements->groupBy('inventory_item_id')->map(function (Collection $group): array {
            $first = $group->first();
            $quantity = max(0.0, -(float) $group->sum(fn ($movement) => (float) $movement->quantity_base));
            $cost = max(0, -(int) $group->sum(fn ($movement) => (int) $movement->value));
            $orders = $group->filter(fn ($movement) => $movement->source_id !== null)
                ->groupBy('source_id')
                ->filter(fn (Collection $moves) => (float) $moves->sum(fn ($m) => (float) $m->quantity_base) < -0.0001)
                ->count();

            return [
                'inventory_item_id' => $first->inventory_item_id,
                'ingredient' => $first->inventoryItem?->name,
                'base_unit' => $first->inventoryItem?->baseUnit?->code,
                'quantity_used' => round($quantity, 4),
                'orders' => $orders,
                'unit_cost' => $quantity > 0 ? round($cost / $quantity, 4) : 0,
                'consumed_cost' => $cost,
                'movements' => $group->count(),
            ];
        })
            ->filter(fn (array $row) => $row['quantity_used'] > 0 || $row['consumed_cost'] > 0)->values()->sortByDesc('consumed_cost')->values();
    }

    /** @param Collection<int, MenuItemVariant> $variants */
    protected function historyRows(string $from, string $to, Collection $variants, ?int $inventoryItemId, string $search): Collection
    {
        $types = [
            StockMovement::TYPE_PURCHASE,
            StockMovement::TYPE_PURCHASE_RETURN,
            StockMovement::TYPE_OPENING,
            StockMovement::TYPE_ADJUSTMENT,
            StockMovement::TYPE_COUNT_CORRECTION,
        ];

        $movementRows = StockMovement::query()
            ->whereIn('type', $types)
            ->whereBetween('business_date', [$from, $to])
            ->with('inventoryItem.baseUnit')
            ->when($inventoryItemId, fn ($query) => $query->where('inventory_item_id', $inventoryItemId))
            ->when($search !== '', fn ($query) => $query->whereHas(
                'inventoryItem',
                fn ($item) => $item->where('name', 'like', '%'.$search.'%'),
            ))
            ->orderByDesc('business_date')
            ->orderByDesc('id')
            ->get()
            ->map(fn (StockMovement $movement): array => [
                'id' => 'movement-'.$movement->id,
                'date' => $movement->business_date?->toDateString(),
                'kind' => 'Ingredient',
                'event' => StockMovement::label($movement->type),
                'item' => $movement->inventoryItem?->name,
                'quantity_base' => (float) $movement->quantity_base,
                'base_unit' => $movement->inventoryItem?->baseUnit?->code,
                'unit_cost' => round((float) $movement->unit_cost, 4),
                'value' => (int) $movement->value,
                'reference' => $movement->reason ?: $movement->source_id,
            ]);

        $recipeVariants = $variants
            ->filter(fn (MenuItemVariant $variant) => $variant->recipe && $variant->recipe->lines->isNotEmpty())
            ->keyBy(fn (MenuItemVariant $variant) => $variant->recipe->id);
        $recipeIds = $recipeVariants->keys()->values();
        $historyAvailable = Schema::hasTable('recipe_cost_histories');
        $history = $historyAvailable
            ? RecipeCostHistory::query()
                ->whereIn('recipe_id', $recipeIds)
                ->whereBetween('changed_at', [$from.' 00:00:00', $to.' 23:59:59'])
                ->orderByDesc('changed_at')
                ->orderByDesc('id')
                ->get()
            : collect();
        $historyRecipeIds = $historyAvailable
            ? RecipeCostHistory::query()->whereIn('recipe_id', $recipeIds)->pluck('recipe_id')->unique()
            : collect();

        $recipeRows = $history->map(function (RecipeCostHistory $snapshot) use ($recipeVariants): ?array {
            $variant = $recipeVariants->get($snapshot->recipe_id);
            if (! $variant) {
                return null;
            }

            return [
                'id' => 'recipe-history-'.$snapshot->id,
                'date' => $snapshot->changed_at?->toDateString(),
                'kind' => 'Recipe',
                'event' => 'Cost changed',
                'item' => trim(($variant->menuItem?->name ?? '').' · '.($variant->name ?? '')),
                'quantity_base' => null,
                'base_unit' => 'portion',
                'unit_cost' => (int) $snapshot->cost,
                'value' => (int) $snapshot->cost,
                'reference' => 'Recipe '.$snapshot->recipe_id,
            ];
        })->filter()->values();

        // Recipes saved before this migration have no snapshot. Show one
        // clearly labelled baseline until their next edit creates real history.
        $baselineRows = $recipeVariants
            ->reject(fn (MenuItemVariant $variant) => $historyRecipeIds->contains($variant->recipe->id))
            ->map(function (MenuItemVariant $variant) use ($from, $to): ?array {
                $date = $variant->recipe->updated_at?->toDateString();
                if (! $date || $date < $from || $date > $to) {
                    return null;
                }

                $cost = $this->costs->costForVariant($variant);

                return [
                    'id' => 'recipe-baseline-'.$variant->recipe->id,
                    'date' => $date,
                    'kind' => 'Recipe',
                    'event' => 'Baseline cost snapshot',
                    'item' => trim(($variant->menuItem?->name ?? '').' · '.($variant->name ?? '')),
                    'quantity_base' => null,
                    'base_unit' => 'portion',
                    'unit_cost' => $cost,
                    'value' => $cost,
                    'reference' => 'Recipe '.$variant->recipe->id,
                ];
            })
            ->filter()
            ->values();

        return $movementRows->concat($recipeRows)->concat($baselineRows)
            ->sortByDesc(fn (array $row) => $row['date'] ?? '')
            ->values();
    }

    protected function recipeRow(MenuItemVariant $variant, ?int $cost, int $price, bool $hasRecipe): array
    {
        return [
            'variant_id' => $variant->id,
            'menu_item' => $variant->menuItem?->name,
            'variant' => $variant->name,
            'category' => $variant->menuItem?->category?->name,
            'category_id' => $variant->menuItem?->category_id,
            'price' => $price,
            'recipe_cost' => $cost,
            'food_cost_percent' => $cost === null ? null : $this->costs->foodCostPercent($cost, $price),
            'margin' => $cost === null ? null : $price - $cost,
            'margin_percent' => $cost === null || $price <= 0 ? null : round(($price - $cost) / $price * 100, 2),
            'ingredients_count' => $variant->recipe?->lines->count() ?? 0,
            'yield' => $hasRecipe ? 1 : null,
            'yield_unit' => $hasRecipe ? 'portion' : null,
            'has_recipe' => $hasRecipe,
        ];
    }
}
