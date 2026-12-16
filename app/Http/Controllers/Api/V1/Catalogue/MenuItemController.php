<?php

namespace App\Http\Controllers\Api\V1\Catalogue;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\V1\Catalogue\Concerns\FlushesMenuCache;
use App\Models\MenuItem;
use App\Models\MenuItemVariant;
use App\Models\ModifierGroup;
use App\Services\ImageStorageService;
use App\Services\RecipeCostService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class MenuItemController extends Controller
{
    use FlushesMenuCache;

    public function __construct(
        protected RecipeCostService $costs,
        protected ImageStorageService $images,
    )
    {
    }

    public function index(Request $request): JsonResponse
    {
        $items = MenuItem::with(['category', 'variants', 'linkedInventoryItem'])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        $visible = $items;

        if ($request->filled('category_id')) {
            $visible = $visible->where('category_id', (int) $request->query('category_id'))->values();
        }
        if ($request->filled('is_active')) {
            $visible = $visible->where('is_active', $request->boolean('is_active'))->values();
        }
        if ($request->filled('is_available')) {
            $visible = $visible->where('is_available', $request->boolean('is_available'))->values();
        }
        if ($search = trim((string) $request->query('search'))) {
            $needle = mb_strtolower($search);
            $visible = $visible->filter(fn (MenuItem $i) => str_contains(
                mb_strtolower($i->name.' '.$i->sku.' '.($i->category?->name ?? '')),
                $needle,
            ))->values();
        }

        return response()->json([
            'data' => $visible->map(fn (MenuItem $i) => $this->listPayload($i))->values(),
            'meta' => [
                // Counted over EVERY item, not the filtered page.
                'kpis' => [
                    'total' => $items->count(),
                    'active' => $items->where('is_active', true)->count(),
                    // Active but marked unavailable: on the menu, off the till.
                    'unavailable' => $items->where('is_active', true)->where('is_available', false)->count(),
                    // A variant priced at zero is given away every time it sells.
                    'unpriced' => $items->filter(
                        fn (MenuItem $i) => $i->variants->isEmpty()
                            || $i->variants->contains(fn ($v) => $v->price->paisa <= 0),
                    )->count(),
                ],
            ],
        ]);
    }

    public function show(MenuItem $menuItem): JsonResponse
    {
        $menuItem->load(['category', 'tax', 'variants.recipe', 'modifierGroups', 'linkedInventoryItem']);

        return response()->json(['data' => $this->detailPayload($menuItem)]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validateData($request);

        $item = DB::transaction(function () use ($data) {
            $item = MenuItem::create($this->itemAttrs($data));
            $this->applyImage($item, $data);
            $this->applyLinkedInventory($item, $data);
            $this->syncVariants($item, $data['variants'] ?? []);
            $this->syncModifierGroups($item, $data['modifier_groups'] ?? []);

            return $item;
        });

        $this->flushMenu();

        return response()->json(['data' => $this->detailPayload($item->fresh(['category', 'tax', 'variants.recipe', 'modifierGroups', 'linkedInventoryItem']))], 201);
    }

    public function update(Request $request, MenuItem $menuItem): JsonResponse
    {
        $data = $this->validateData($request, $menuItem);

        $this->assertMayChangePrices($request, $menuItem, $data);

        DB::transaction(function () use ($menuItem, $data) {
            $menuItem->update($this->itemAttrs($data, $menuItem));
            $this->applyImage($menuItem, $data);
            $this->applyLinkedInventory($menuItem, $data);
            if (array_key_exists('variants', $data)) {
                $this->syncVariants($menuItem, $data['variants']);
            }
            if (array_key_exists('modifier_groups', $data)) {
                $this->syncModifierGroups($menuItem, $data['modifier_groups']);
            }
        });

        $this->flushMenu();

        return response()->json(['data' => $this->detailPayload($menuItem->fresh(['category', 'tax', 'variants.recipe', 'modifierGroups', 'linkedInventoryItem']))]);
    }

    public function destroy(MenuItem $menuItem): JsonResponse
    {
        $this->images->delete($menuItem->image);
        $this->deleteRecipesOf($menuItem->variants()->pluck('id')->all());
        $menuItem->delete();
        $this->flushMenu();

        return response()->json(['message' => 'Menu item deleted.']);
    }

    /**
     * Copy an item, with its variants, their RECIPES, and its modifier groups.
     *
     * Half a menu is one dish with a different topping, and retyping four
     * variants and a recipe to change one line is how a menu stops being kept
     * up to date. The copy arrives INACTIVE: it is a draft until somebody has
     * looked at it, and a half-edited duplicate must never reach the till.
     */
    public function duplicate(MenuItem $menuItem): JsonResponse
    {
        $menuItem->load(['variants.recipe.lines', 'modifierGroups']);

        $copy = DB::transaction(function () use ($menuItem) {
            $name = $this->uniqueName($menuItem->name);

            $copy = MenuItem::create([
                'category_id' => $menuItem->category_id,
                'tax_id' => $menuItem->tax_id,
                'name' => $name,
                'description' => $menuItem->description,
                'sku' => $this->uniqueSku($name),
                // The photo is deliberately not copied: two items pointing at
                // one file means deleting either takes the other's picture.
                'image' => null,
                'allows_half_and_half' => $menuItem->allows_half_and_half,
                'is_active' => false,
                'is_available' => $menuItem->is_available,
                'sort_order' => $menuItem->sort_order,
            ]);

            foreach ($menuItem->variants as $variant) {
                $newVariant = $copy->variants()->create([
                    'name' => $variant->name,
                    'price' => $variant->price->paisa,
                    'sku' => $this->uniqueVariantSku($copy, $variant->name),
                    'is_default' => $variant->is_default,
                    'is_active' => $variant->is_active,
                    'sort_order' => $variant->sort_order,
                ]);

                $this->copyRecipe($variant, $newVariant);
            }

            foreach ($menuItem->modifierGroups as $group) {
                $copy->modifierGroups()->attach($group->id, [
                    'tenant_id' => $copy->tenant_id,
                    'min_selections' => $group->pivot->min_selections,
                    'max_selections' => $group->pivot->max_selections,
                    'is_required' => $group->pivot->is_required,
                    'is_enabled' => $group->pivot->is_enabled ?? true,
                    'sort_order' => $group->pivot->sort_order,
                ]);
            }

            return $copy;
        });

        $this->flushMenu();

        return response()->json([
            'data' => $this->detailPayload($copy->load(['category', 'tax', 'variants.recipe', 'modifierGroups', 'linkedInventoryItem'])),
        ], 201);
    }

    /** "Margherita Pizza (copy)", then (copy 2) — never a silent duplicate name. */
    protected function uniqueName(string $name): string
    {
        $candidate = "{$name} (copy)";
        $suffix = 1;

        while (MenuItem::where('name', $candidate)->exists()) {
            $suffix++;
            $candidate = "{$name} (copy {$suffix})";
        }

        return $candidate;
    }

    /** A variant is only worth copying with the recipe that costs it. */
    protected function copyRecipe(MenuItemVariant $from, MenuItemVariant $to): void
    {
        $recipe = $from->recipe;

        if (! $recipe) {
            return;
        }

        $copy = $to->recipe()->create(['notes' => $recipe->notes]);

        foreach ($recipe->lines as $line) {
            $copy->lines()->create([
                'inventory_item_id' => $line->inventory_item_id,
                'unit_id' => $line->unit_id,
                'quantity' => $line->quantity,
                'quantity_base' => $line->quantity_base,
                'waste_pct' => $line->waste_pct,
            ]);
        }
    }

    /**
     * Set (or clear) the item's photo, deleting the file it replaces so the
     * disk does not fill up with superseded pictures. Handled outside
     * itemAttrs() because that helper drops nulls, and a null image is a
     * deliberate "remove the photo" rather than "leave it alone".
     */
    protected function applyImage(MenuItem $item, array $data): void
    {
        if (! array_key_exists('image', $data)) {
            return;
        }

        $new = $data['image'] ?: null;

        if ($new === $item->image) {
            return;
        }

        $this->images->delete($item->image);
        $item->update(['image' => $new]);
    }

    /**
     * Set (or clear) the item's DIRECT stock link.
     *
     * Handled outside itemAttrs() because that helper drops nulls, and a null
     * here is a deliberate "stop deducting this inventory item" rather than
     * "leave it alone".
     */
    protected function applyLinkedInventory(MenuItem $item, array $data): void
    {
        if (! array_key_exists('linked_inventory_item_id', $data)) {
            return;
        }

        $item->update(['linked_inventory_item_id' => $data['linked_inventory_item_id'] ?: null]);
    }

    protected function itemAttrs(array $data, ?MenuItem $item = null): array
    {
        $name = $data['name'] ?? $item?->name;

        return array_filter([
            'category_id' => $data['category_id'] ?? $item?->category_id,
            'tax_id' => $data['tax_id'] ?? $item?->tax_id,
            'name' => $name,
            'description' => $data['description'] ?? $item?->description,
            // A code nobody typed beats a blank one: it is what the till's
            // search, a barcode label and every report look for.
            'sku' => $data['sku'] ?? $item?->sku ?? ($name ? $this->uniqueSku($name) : null),
            'is_active' => $data['is_active'] ?? $item?->is_active ?? true,
            'is_available' => $data['is_available'] ?? $item?->is_available ?? true,
            'allows_half_and_half' => $data['allows_half_and_half'] ?? $item?->allows_half_and_half ?? false,
            'sort_order' => $data['sort_order'] ?? $item?->sort_order ?? 0,
        ], fn ($v) => $v !== null);
    }

    /**
     * A SKU from the item's name — MARGHERITA-PIZZA, then -2, -3 …
     *
     * The screen derives the same code live as the name is typed, so what is
     * saved is what was shown unless that exact code is already taken.
     */
    public static function skuFrom(string $name): string
    {
        $slug = Str::upper(Str::slug($name, '-'));

        return $slug === '' ? 'ITEM' : Str::limit($slug, 24, '');
    }

    protected function uniqueSku(string $name): string
    {
        $base = self::skuFrom($name);
        $candidate = $base;
        $suffix = 1;

        while (MenuItem::where('sku', $candidate)->exists()) {
            $suffix++;
            $candidate = "{$base}-{$suffix}";
        }

        return $candidate;
    }

    /**
     * A variant's code: the item's, with the variant's name on the end —
     * MARGHERITA-PIZZA-LARGE. Unique across every variant, because a code that
     * matches two things cannot be scanned or mapped to an aggregator's menu.
     */
    public static function variantSkuFrom(?string $itemSku, string $itemName, string $variantName): string
    {
        $base = $itemSku ?: self::skuFrom($itemName);
        if (self::skuFrom($variantName) === self::skuFrom($itemName)) {
            return Str::limit($base, 48, '');
        }

        return Str::limit($base.'-'.self::skuFrom($variantName), 48, '');
    }

    protected function uniqueVariantSku(MenuItem $item, string $variantName, ?int $ignoreId = null): string
    {
        $base = self::variantSkuFrom($item->sku, $item->name, $variantName);
        $candidate = $base;
        $suffix = 1;

        while (
            MenuItemVariant::where('sku', $candidate)
                ->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))
                ->exists()
        ) {
            $suffix++;
            $candidate = "{$base}-{$suffix}";
        }

        return $candidate;
    }

    /**
     * Upsert variants; ensure exactly one default.
     *
     * The ITEM's code names the product; a VARIANT's names the thing actually
     * rung up, because a Large Margherita and a Regular one are different
     * lines on a receipt. A variant left without one takes the item's code
     * with its own name on the end.
     */
    protected function syncVariants(MenuItem $item, array $variants): void
    {
        $keptIds = [];
        $hasDefault = false;
        foreach ($variants as $i => $v) {
            $attrs = [
                'name' => $v['name'],
                'price' => (int) ($v['price'] ?? 0),
                'sku' => $v['sku'] ?? $this->uniqueVariantSku($item, $v['name'], $v['id'] ?? null),
                'is_default' => (bool) ($v['is_default'] ?? false),
                'is_active' => (bool) ($v['is_active'] ?? true),
                'sort_order' => $v['sort_order'] ?? $i,
            ];
            if ($attrs['is_default']) {
                $hasDefault = true;
            }

            if (! empty($v['id']) && ($existing = $item->variants()->whereKey($v['id'])->first())) {
                $existing->update($attrs);
                $keptIds[] = $existing->id;
            } else {
                $keptIds[] = $item->variants()->create($attrs)->id;
            }
        }

        $dropped = $item->variants()->whereNotIn('id', $keptIds ?: [0])->pluck('id')->all();
        $this->deleteRecipesOf($dropped);
        $item->variants()->whereKey($dropped)->delete();

        // Guarantee a default variant exists.
        if (! $hasDefault && $item->variants()->count() > 0) {
            $item->variants()->orderBy('sort_order')->first()?->update(['is_default' => true]);
        }
    }

    /** Sync modifier groups with their per-item selection rules (pivot). */
    protected function syncModifierGroups(MenuItem $item, array $groups): void
    {
        $sync = [];
        foreach ($groups as $i => $g) {
            $sync[$g['modifier_group_id']] = [
                'tenant_id' => $item->tenant_id,
                'min_selections' => $g['min_selections'] ?? 0,
                'max_selections' => $g['max_selections'] ?? null,
                'is_required' => (bool) ($g['is_required'] ?? false),
                'is_enabled' => (bool) ($g['is_enabled'] ?? true),
                'sort_order' => $g['sort_order'] ?? $i,
            ];
        }
        $item->modifierGroups()->sync($sync);
    }

    /**
     * Editing an item and repricing it are separate permissions: a supervisor
     * may fix a description or a photo without being able to move the money.
     *
     * Only an actual change is blocked — a normal edit that happens to echo the
     * existing prices back goes through untouched.
     *
     * @param  array<string, mixed>  $data
     */
    protected function assertMayChangePrices(Request $request, MenuItem $menuItem, array $data): void
    {
        if (! array_key_exists('variants', $data) || $request->user()->can('catalogue.menu-items.change_price')) {
            return;
        }

        $current = $menuItem->variants()->pluck('price', 'id');

        foreach ($data['variants'] as $variant) {
            $id = $variant['id'] ?? null;
            $price = (int) ($variant['price'] ?? 0);

            // A brand-new variant sets a price by definition.
            $changed = $id === null
                ? true
                : (int) ($current[$id] ?? 0) !== $price;

            if ($changed) {
                abort(403, 'You do not have permission to change selling prices.');
            }
        }
    }

    protected function validateData(Request $request, ?MenuItem $item = null): array
    {
        $required = $item ? 'sometimes' : 'required';
        $tenantId = $request->user()->tenant_id;

        // An untouched photo comes back as the path already stored. Accept it
        // as "no change" even if it predates the current path format, so
        // saving an edit form without touching the photo never fails on it.
        if ($item && $item->image !== null && $request->input('image') === $item->image) {
            $request->offsetUnset('image');
        }

        // One code, one product: a SKU may be shared inside this item (a lone
        // variant takes the item's own code) but never with another item or
        // another item's variant — aggregator mapping and reports key on it.
        $skuFree = function (string $attribute, $value, \Closure $fail) use ($item) {
            if ($value === null || $value === '') {
                return;
            }
            $taken = MenuItem::where('sku', $value)->when($item, fn ($q) => $q->whereKeyNot($item->id))->exists()
                || MenuItemVariant::where('sku', $value)->when($item, fn ($q) => $q->where('menu_item_id', '!=', $item->id))->exists();
            if ($taken) {
                $fail("The SKU {$value} is already used by another menu item.");
            }
        };

        $optionCounts = ModifierGroup::withCount(['modifiers' => fn ($q) => $q->where('is_active', true)])
            ->whereIn('id', collect($request->input('modifier_groups', []))->pluck('modifier_group_id')->filter()->all())
            ->get()->keyBy('id');
        $withinOptions = function (string $attribute, $value, \Closure $fail) use ($request, $optionCounts) {
            $index = explode('.', $attribute)[1] ?? null;
            $group = $optionCounts[(int) $request->input("modifier_groups.{$index}.modifier_group_id")] ?? null;
            if ($group && $value !== null && (int) $value > $group->modifiers_count) {
                $fail("{$group->name} has only {$group->modifiers_count} ".($group->modifiers_count === 1 ? 'option' : 'options')
                    .', so '.(str_ends_with($attribute, 'min_selections') ? 'min' : 'max')." picks cannot be more than {$group->modifiers_count}.");
            }
        };

        $data = $request->validate([
            'name' => [$required, 'string', 'max:255'],
            'category_id' => ['sometimes', 'nullable', Rule::exists('categories', 'id')->where('tenant_id', $tenantId)],
            'tax_id' => ['sometimes', 'nullable', Rule::exists('taxes', 'id')->where('tenant_id', $tenantId)],
            'description' => ['sometimes', 'nullable', 'string'],
            'sku' => ['sometimes', 'nullable', 'string', 'max:255', $skuFree],
            // Path handed back by POST /uploads/image; null clears the photo.
            'image' => [
                'sometimes', 'nullable', 'string',
                // Only a path this app itself issued: the value is stored and
                // later turned into a URL, so a client must not be able to
                // point it anywhere it likes.
                'regex:/^(menu|combos)\/[A-Za-z0-9]+\.(jpg|jpeg|png|webp)$/i',
            ],
            'is_active' => ['sometimes', 'boolean'],
            'is_available' => ['sometimes', 'boolean'],
            'allows_half_and_half' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:99999'],
            // The inventory item this menu item deducts directly when sold.
            'linked_inventory_item_id' => [
                'sometimes', 'nullable',
                Rule::exists('inventory_items', 'id')->where('tenant_id', $tenantId),
            ],
            'variants' => [$required, 'array', 'min:1'],
            'variants.*.id' => ['sometimes', 'nullable', 'integer'],
            'variants.*.name' => ['required_with:variants', 'string', 'max:255', 'distinct:ignore_case'],
            'variants.*.price' => ['required_with:variants', 'integer', 'min:0', 'max:10000000'],
            // A variant's own code — what is actually scanned and rung up.
            'variants.*.sku' => ['sometimes', 'nullable', 'string', 'max:255', 'distinct:ignore_case', $skuFree],
            'variants.*.is_default' => ['sometimes', 'boolean'],
            'variants.*.is_active' => ['sometimes', 'boolean'],
            'variants.*.sort_order' => ['sometimes', 'integer', 'min:0', 'max:99999'],
            'modifier_groups' => ['sometimes', 'array'],
            'modifier_groups.*.modifier_group_id' => ['required_with:modifier_groups', Rule::exists('modifier_groups', 'id')->where('tenant_id', $tenantId)],
            'modifier_groups.*.min_selections' => ['sometimes', 'integer', 'min:0', $withinOptions],
            'modifier_groups.*.max_selections' => ['sometimes', 'nullable', 'integer', 'min:1', $withinOptions,
                function (string $attribute, $value, \Closure $fail) use ($request) {
                    $index = explode('.', $attribute)[1] ?? null;
                    $min = (int) $request->input("modifier_groups.{$index}.min_selections", 0);
                    if ($value !== null && (int) $value < $min) {
                        $fail('Max selections cannot be less than min selections.');
                    }
                },
            ],
            'modifier_groups.*.is_required' => ['sometimes', 'boolean'],
            'modifier_groups.*.is_enabled' => ['sometimes', 'boolean'],
            'modifier_groups.*.sort_order' => ['sometimes', 'integer', 'min:0', 'max:99999'],
        ], [
            'variants.*.name.required_with' => 'Every variant needs a name.',
            'variants.*.name.distinct' => 'Two variants have the same name. Give each variant its own name.',
            'variants.*.name.max' => 'A variant name can be at most 255 characters.',
            'variants.*.sku.distinct' => 'Two variants have the same SKU. Give each variant its own SKU.',
            'variants.*.sku.max' => 'A SKU can be at most 255 characters.',
            'variants.*.price.required_with' => 'Enter a price.',
            'variants.*.price.integer' => 'Enter the price as a number.',
            'variants.*.price.min' => 'The price must be 0 or more.',
            'variants.*.price.max' => 'The price cannot be more than Rs 100,000.',
            'variants.min' => 'Add at least one variant.',
            'variants.required' => 'Add at least one variant.',
        ]);

        if (collect($data['variants'] ?? [])->filter(fn ($v) => ! empty($v['is_default']))->count() > 1) {
            throw ValidationException::withMessages([
                'variants' => 'Only one variant can be the default.',
            ]);
        }

        return $data;
    }

    protected function listPayload(MenuItem $i): array
    {
        $default = $i->variants->firstWhere('is_default', true) ?? $i->variants->first();

        return [
            'id' => $i->id,
            'name' => $i->name,
            'category' => $i->category?->name,
            'category_id' => $i->category_id,
            'image_url' => $this->images->url($i->image),
            'sku' => $i->sku,
            'variants_count' => $i->variants->count(),
            'variants' => $i->variants->map(fn ($v) => ['id' => $v->id, 'name' => $v->name, 'sku' => $v->sku])->values(),
            'price_from' => $i->variants->min(fn ($v) => $v->price->paisa),
            'default_price' => $default?->price->paisa,
            'linked_inventory_item_id' => $i->linked_inventory_item_id,
            'is_active' => $i->is_active,
            'is_available' => $i->is_available,
        ];
    }

    protected function detailPayload(MenuItem $i): array
    {
        return [
            'id' => $i->id,
            'name' => $i->name,
            'description' => $i->description,
            'sku' => $i->sku,
            'image' => $i->image,
            'image_url' => $this->images->url($i->image),
            // The inventory item this menu item deducts directly when sold.
            'linked_inventory_item_id' => $i->linked_inventory_item_id,
            'linked_inventory_item' => $i->linkedInventoryItem?->name,
            'category_id' => $i->category_id,
            // Named as well as keyed, so the show page needs no second lookup.
            'category' => $i->category?->name,
            'tax_id' => $i->tax_id,
            'tax' => $i->tax ? [
                'name' => $i->tax->name,
                'rate' => (float) $i->tax->rate,
                'is_inclusive' => (bool) $i->tax->is_inclusive,
            ] : null,
            'is_active' => $i->is_active,
            'is_available' => $i->is_available,
            'allows_half_and_half' => $i->allows_half_and_half,
            'sort_order' => $i->sort_order,
            'variants' => $i->variants->map(function (MenuItemVariant $v) {
                $cost = $this->costs->costForVariant($v);

                return [
                    'id' => $v->id,
                    'name' => $v->name,
                    'price' => $v->price->paisa,
                    'sku' => $v->sku,
                    'is_default' => $v->is_default,
                    'is_active' => $v->is_active,
                    'sort_order' => $v->sort_order,
                    'food_cost' => $cost,
                    'food_cost_percent' => $this->costs->foodCostPercent($cost, $v->price->paisa),
                ];
            })->values(),
            'modifier_groups' => $i->modifierGroups->map(fn ($g) => [
                'modifier_group_id' => $g->id,
                'name' => $g->name,
                'min_selections' => (int) $g->pivot->min_selections,
                'max_selections' => $g->pivot->max_selections !== null ? (int) $g->pivot->max_selections : null,
                'is_required' => (bool) $g->pivot->is_required,
                'is_enabled' => (bool) ($g->pivot->is_enabled ?? true),
                'sort_order' => (int) $g->pivot->sort_order,
            ])->values(),
        ];
    }
    protected function deleteRecipesOf(array $variantIds): void
    {
        if ($variantIds === []) {
            return;
        }

        \App\Models\Recipe::where('recipeable_type', (new MenuItemVariant)->getMorphClass())
            ->whereIn('recipeable_id', $variantIds)
            ->delete();
    }
}
