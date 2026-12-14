<?php

namespace App\Http\Controllers\Api\V1\Catalogue;

use App\Http\Controllers\Controller;
use App\Models\InventoryItem;
use App\Models\Modifier;
use App\Models\MenuItemVariant;
use App\Models\Recipe;
use App\Models\RecipeCostHistory;
use App\Models\Unit;
use App\Services\RecipeCostService;
use App\Services\UnitConverter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Recipe builder for the two recipe levels that store lines: a variant recipe
 * and a modifier recipe (e.g. extra cheese +40g, no onion −15g). Half-and-half
 * is resolved at order time from two variant recipes at 0.5× each — nothing to
 * store here.
 */
class RecipeController extends Controller
{
    public function __construct(
        protected UnitConverter $converter,
        protected RecipeCostService $costs,
    ) {
    }

    /**
     * Every variant that could carry a recipe, and whether it does.
     *
     * The screen is really a list of things the kitchen sells, sorted by how
     * much is known about what they cost. A variant with no recipe has no food
     * cost at all, which means its margin is a guess — so those are counted
     * and filterable rather than hidden among the costed ones.
     */
    public function index(Request $request): JsonResponse
    {
        $variants = MenuItemVariant::with(['menuItem.category', 'recipe.lines'])
            ->get()
            ->sortBy(fn (MenuItemVariant $v) => [$v->menuItem?->name, $v->sort_order])
            ->values();

        $rows = $variants->map(function (MenuItemVariant $v) {
            $price = $v->price->paisa;
            $hasRecipe = $v->recipe !== null && $v->recipe->lines->isNotEmpty();
            // No recipe means no food cost — NOT a food cost of nothing, which
            // would read on the screen as a perfect margin.
            $cost = $hasRecipe ? $this->costs->costForVariant($v) : null;

            return [
                'variant_id' => $v->id,
                'variant' => $v->name,
                'sku' => $v->sku,
                'menu_item_id' => $v->menu_item_id,
                'menu_item' => $v->menuItem?->name,
                'category' => $v->menuItem?->category?->name,
                'category_id' => $v->menuItem?->category_id,
                'price' => $price,
                'has_recipe' => $hasRecipe,
                'lines_count' => $v->recipe?->lines->count() ?? 0,
                'food_cost' => $cost,
                'food_cost_percent' => $cost === null ? null : $this->costs->foodCostPercent($cost, $price),
                'margin' => $cost !== null ? $price - $cost : null,
                'is_active' => (bool) $v->is_active,
            ];
        });

        $visible = $rows;

        if ($request->filled('category_id')) {
            $visible = $visible->where('category_id', (int) $request->query('category_id'))->values();
        }
        if ($state = $request->query('state')) {
            $visible = $visible->filter(fn (array $r) => match ($state) {
                'costed' => $r['has_recipe'],
                'missing' => ! $r['has_recipe'],
                // The ones actually losing money on every plate.
                'high' => $r['food_cost_percent'] !== null && $r['food_cost_percent'] > 35,
                default => true,
            })->values();
        }
        if ($q = trim((string) $request->query('q'))) {
            $needle = mb_strtolower($q);
            $visible = $visible->filter(fn (array $r) => str_contains(
                mb_strtolower($r['menu_item'].' '.$r['variant'].' '.$r['sku'].' '.$r['category']),
                $needle,
            ))->values();
        }

        $costed = $rows->where('has_recipe', true);

        return response()->json([
            'data' => $visible->values(),
            'meta' => [
                // Counted over EVERY variant, not the filtered page.
                'kpis' => [
                    'total' => $rows->count(),
                    'costed' => $costed->count(),
                    'missing' => $rows->where('has_recipe', false)->count(),
                    'high_cost' => $rows->filter(
                        fn (array $r) => $r['food_cost_percent'] !== null && $r['food_cost_percent'] > 35,
                    )->count(),
                    // The average only means anything across the costed ones.
                    'average_food_cost' => $costed->isEmpty()
                        ? null
                        : round($costed->avg('food_cost_percent'), 1),
                ],
            ],
        ]);
    }

    public function showForVariant(MenuItemVariant $variant): JsonResponse
    {
        return response()->json(['data' => $this->payload($variant, $variant->recipe, $variant->price->paisa)]);
    }

    public function saveForVariant(Request $request, MenuItemVariant $variant): JsonResponse
    {
        $recipe = $this->save($variant, $request);

        return response()->json(['data' => $this->payload($variant, $recipe, $variant->price->paisa)]);
    }

    public function showForModifier(Modifier $modifier): JsonResponse
    {
        return response()->json(['data' => $this->payload($modifier, $modifier->recipe, $modifier->price_delta->paisa)]);
    }

    public function saveForModifier(Request $request, Modifier $modifier): JsonResponse
    {
        $recipe = $this->save($modifier, $request);

        return response()->json(['data' => $this->payload($modifier, $recipe, $modifier->price_delta->paisa)]);
    }

    /**
     * Replace a recipeable's recipe lines. Quantities are converted to each
     * inventory item's base unit on write.
     */
    protected function save(Model $recipeable, Request $request): Recipe
    {
        $tenantId = $recipeable->tenant_id;
        $data = $request->validate([
            'notes' => ['sometimes', 'nullable', 'string', 'max:500'],
            'lines' => ['present', 'array'],
            'lines.*.inventory_item_id' => ['required', Rule::exists('inventory_items', 'id')->where('tenant_id', $tenantId)],
            'lines.*.unit_id' => ['required', Rule::exists('units', 'id')->where('tenant_id', $tenantId)],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:1000000'],
            'lines.*.waste_pct' => ['sometimes', 'numeric', 'min:0', 'max:100'],
        ], [
            'lines.*.quantity.gt' => 'Each ingredient quantity must be more than zero.',
            'lines.*.quantity.max' => 'That ingredient quantity is too large.',
        ]);

        return DB::transaction(function () use ($recipeable, $data) {
            /** @var Recipe $recipe */
            $recipe = $recipeable->recipe()->firstOrCreate(
                [],
                ['tenant_id' => $recipeable->tenant_id, 'notes' => $data['notes'] ?? null],
            );
            if (array_key_exists('notes', $data)) {
                $recipe->update(['notes' => $data['notes']]);
            }

            $recipe->lines()->delete();

            $itemBaseUnits = InventoryItem::whereIn('id', collect($data['lines'])->pluck('inventory_item_id'))
                ->pluck('base_unit_id', 'id');

            foreach ($data['lines'] as $i => $line) {
                $baseUnitId = (int) $itemBaseUnits[$line['inventory_item_id']];

                // An ingredient can only be measured in its own unit or one
                // built on it — flour kept in grams is g or kg, never litres.
                // The form only offers those; this is what stops the rest.
                if (! $this->sharesBase((int) $line['unit_id'], $baseUnitId)) {
                    throw ValidationException::withMessages([
                        "lines.{$i}.unit_id" => 'That unit does not measure the same thing as the ingredient.',
                    ]);
                }

                $qtyBase = $this->converter->toBase((float) $line['quantity'], (int) $line['unit_id'], $baseUnitId);

                $recipe->lines()->create([
                    'tenant_id' => $recipeable->tenant_id,
                    'inventory_item_id' => $line['inventory_item_id'],
                    'unit_id' => $line['unit_id'],
                    'quantity' => $line['quantity'],
                    'quantity_base' => $qtyBase,
                    'waste_pct' => $line['waste_pct'] ?? 0,
                ]);
            }

            $recipe = $recipe->fresh('lines');
            $cost = $this->costs->costForRecipe($recipe);
            $sellingPrice = $recipeable instanceof MenuItemVariant
                ? $recipeable->price->paisa
                : ($recipeable instanceof Modifier ? $recipeable->price_delta->paisa : null);
            if (Schema::hasTable('recipe_cost_histories')) {
                $previous = RecipeCostHistory::where('recipe_id', $recipe->id)->latest('id')->first();

                if (! $previous || (int) $previous->cost !== $cost || $previous->selling_price !== $sellingPrice) {
                    RecipeCostHistory::create([
                        'tenant_id' => $recipeable->tenant_id,
                        'recipe_id' => $recipe->id,
                        'cost' => $cost,
                        'selling_price' => $sellingPrice,
                        'changed_at' => now(),
                    ]);
                }
            }

            return $recipe;
        });
    }

    /** Whether two units end up at the same base — a kg and a g do; a litre does not. */
    protected function sharesBase(int $unitId, int $baseUnitId): bool
    {
        if ($unitId === $baseUnitId) {
            return true;
        }

        $unit = Unit::find($unitId);
        $base = Unit::find($baseUnitId);

        return $unit && $base && $unit->baseId() === $base->baseId();
    }

    protected function payload(Model $recipeable, ?Recipe $recipe, int $pricePaisa): array
    {
        $recipe?->loadMissing('lines.inventoryItem.baseUnit', 'lines.unit');
        $cost = $this->costs->costForRecipe($recipe);

        return [
            'recipeable_type' => class_basename($recipeable),
            'recipeable_id' => $recipeable->getKey(),
            'notes' => $recipe?->notes,
            'lines' => $recipe ? $recipe->lines->map(fn ($l) => [
                'id' => $l->id,
                'inventory_item_id' => $l->inventory_item_id,
                'inventory_item' => $l->inventoryItem?->name,
                'unit_id' => $l->unit_id,
                'unit' => $l->unit?->code,
                'quantity' => (float) $l->quantity,
                'quantity_base' => (float) $l->quantity_base,
                'base_unit' => $l->inventoryItem?->baseUnit?->code,
                'waste_pct' => (float) $l->waste_pct,
                'line_cost' => (int) round((float) $l->quantity_base * (float) ($l->inventoryItem->cost_per_base_unit ?? 0) * (1 + (float) $l->waste_pct / 100)),
            ])->values() : [],
            'food_cost' => $cost,
            'price' => $pricePaisa,
            'food_cost_percent' => $this->costs->foodCostPercent($cost, $pricePaisa),
        ];
    }
}