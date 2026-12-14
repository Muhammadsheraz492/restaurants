<?php

namespace App\Http\Controllers\Api\V1\Catalogue;

use App\Http\Controllers\Controller;
use App\Models\GoodsReceiptLine;
use App\Models\InventoryItem;
use App\Models\PurchaseOrderLine;
use App\Models\PurchaseReturnLine;
use App\Models\RecipeLine;
use App\Models\Stock;
use App\Models\StockCountLine;
use App\Models\StockMovement;
use App\Models\WastageLine;
use App\Services\StockMovementService;
use App\Services\StockPositionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class InventoryItemController extends Controller
{
    /** item id => what it currently sells for, read once for the whole list. */
    protected $sellingPrices;

    public function __construct(
        protected StockMovementService $stock,
        protected StockPositionService $position,
    ) {
        $this->sellingPrices = collect();
    }

    /**
     * One item in full: its details, the batches on the shelf and its ledger.
     *
     * The same assembly the stock screens use, so the catalogue and the stock
     * pages can never quote different numbers for the same item.
     */
    public function show(InventoryItem $inventoryItem): JsonResponse
    {
        return response()->json(['data' => $this->position->for($inventoryItem)]);
    }

    public function index(Request $request): JsonResponse
    {
        $items = InventoryItem::with(['baseUnit', 'category'])->orderBy('name')->get();

        // What each item sells for lives on its batches, so they are read once
        // for the whole list rather than once per row.
        $this->sellingPrices = Stock::whereIn('inventory_item_id', $items->pluck('id'))
            ->fefo()
            ->get()
            ->groupBy('inventory_item_id')
            ->map(fn ($batches) => $this->position->sellingPrice($batches));

        $visible = $items;

        if ($categoryId = $request->query('category_id')) {
            $visible = $visible->where('category_id', (int) $categoryId)->values();
        }
        if ($unitId = $request->query('base_unit_id')) {
            $visible = $visible->where('base_unit_id', (int) $unitId)->values();
        }
        if ($request->filled('is_active')) {
            $visible = $visible->where('is_active', $request->boolean('is_active'))->values();
        }
        if ($q = trim((string) $request->query('q'))) {
            $needle = mb_strtolower($q);
            $visible = $visible->filter(fn (InventoryItem $i) => str_contains(
                mb_strtolower($i->name.' '.$i->sku.' '.($i->category?->name ?? '')),
                $needle,
            ))->values();
        }

        return response()->json([
            'data' => $visible->map(fn (InventoryItem $i) => $this->payload($i))->values(),
            'meta' => [
                // Counted over EVERY item, not the filtered page.
                'kpis' => [
                    'total' => $items->count(),
                    'active' => $items->where('is_active', true)->count(),
                    'uncategorised' => $items->whereNull('category_id')->count(),
                    // An ingredient with no cost silently makes every recipe
                    // that uses it look free.
                    'no_cost' => $items->filter(fn (InventoryItem $i) => (float) $i->cost_per_base_unit <= 0)->count(),
                ],
            ],
        ]);
    }

    /**
     * Create the item, and put its first stock on the shelf.
     *
     * The item is an identity — a name, a code, what it is measured in.
     * Everything about the stock itself (what it cost, what it sells for, when
     * it goes off, how much there is) belongs to the BATCH, so opening stock is
     * recorded as an `opening` movement: it creates the batch, moves on-hand,
     * and posts Dr Inventory · Cr Opening Balance Equity, because stock the
     * business already owns has to appear on the balance sheet.
     */
    public function store(Request $request): JsonResponse
    {
        $opening = $this->validateOpeningStock($request);

        $item = DB::transaction(function () use ($request, $opening) {
            $item = InventoryItem::create($this->validateData($request));

            if ($opening !== null) {
                $this->recordOpeningStock($item, $opening, $request);
            }

            return $item;
        });

        return response()->json(['data' => $this->payload($item->fresh(['baseUnit', 'category']))], 201);
    }

    public function update(Request $request, InventoryItem $inventoryItem): JsonResponse
    {
        // Opening stock is a creation-time thing: an item that already exists
        // gets more stock through a delivery or a stock movement, both of which
        // say where it came from.
        $inventoryItem->update($this->validateData($request, $inventoryItem));

        return response()->json(['data' => $this->payload($inventoryItem->load(['baseUnit', 'category']))]);
    }

    /**
     * The opening-stock block, in the item's own unit.
     *
     * @return array<string, mixed>|null  null when no opening stock was given
     */
    protected function validateOpeningStock(Request $request): ?array
    {
        $data = $request->validate([
            // All of these are in the item's OWN unit — it has exactly one,
            // and it is the unit everything about the item is expressed in.
            'opening_stock' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'opening_unit_cost' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'opening_selling_price' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'opening_expiry_date' => ['sometimes', 'nullable', 'date'],
        ], [
            'opening_stock.min' => 'Opening stock must be 0 or more.',
            'opening_unit_cost.min' => 'The cost must be 0 or more.',
            'opening_selling_price.min' => 'The selling price must be 0 or more.',
        ]);

        $quantity = (float) ($data['opening_stock'] ?? 0);

        if ($quantity <= 0) {
            return null;
        }

        if ($request->boolean('track_expiry') && empty($data['opening_expiry_date'])) {
            throw ValidationException::withMessages([
                'opening_expiry_date' => 'This item is tracked by expiry, so its opening stock needs a date.',
            ]);
        }

        return $data;
    }

    /**
     * Turn the opening block into one `opening` movement.
     *
     * An item has exactly ONE unit, and everything about it — how much there
     * is, what it cost, what it sells for — is expressed in that unit. There is
     * nothing to convert, and nothing to get out by a factor of a thousand.
     */
    protected function recordOpeningStock(InventoryItem $item, array $opening, Request $request): void
    {
        $quantityBase = (float) $opening['opening_stock'];
        $unitCost = (float) ($opening['opening_unit_cost'] ?? 0);
        $sellingPrice = isset($opening['opening_selling_price']) && $opening['opening_selling_price'] !== null
            ? (int) round((float) $opening['opening_selling_price'])
            : null;

        $this->stock->record($item, StockMovement::TYPE_OPENING, $quantityBase, [
            'branch_id' => $request->attributes->get('branch_id'),
            'unit_cost' => $unitCost,
            'selling_price' => $sellingPrice,
            'expiry_date' => $opening['opening_expiry_date'] ?? null,
            'batch_number' => 'OPENING',
            'reason_code' => 'opening_stock',
            'reason' => "Opening stock — {$item->name}",
            'created_by' => $request->user()->id,
        ]);

        // The first cost the item has ever had. Every delivery from here rolls
        // the weighted average forward from it.
        if ($unitCost > 0) {
            $item->forceFill(['cost_per_base_unit' => round($unitCost, 4)])->save();
        }
    }

    public function destroy(InventoryItem $inventoryItem): JsonResponse
    {
        $id = $inventoryItem->id;

        $inUse = StockMovement::where('inventory_item_id', $id)->exists()
            || RecipeLine::where('inventory_item_id', $id)->exists()
            || PurchaseOrderLine::where('inventory_item_id', $id)->exists()
            || GoodsReceiptLine::where('inventory_item_id', $id)->exists()
            || PurchaseReturnLine::where('inventory_item_id', $id)->exists()
            || WastageLine::where('inventory_item_id', $id)->exists()
            || StockCountLine::where('inventory_item_id', $id)->exists();

        abort_if($inUse, 422, "{$inventoryItem->name} has stock history or is used in recipes or documents, so it can't be deleted. Deactivate it instead.");

        $inventoryItem->delete();

        return response()->json(['message' => 'Inventory item deleted.']);
    }

    /**
     * The item's own fields — its identity, and nothing about the stock.
     *
     * Cost is deliberately NOT here: it is the weighted average of what is
     * actually on the shelf, seeded by opening stock and rolled forward by
     * every delivery. Typing it by hand would let the books disagree with the
     * batches they are supposed to be summarising.
     */
    protected function validateData(Request $request, ?InventoryItem $item = null): array
    {
        $tenantId = $request->user()->tenant_id;
        $required = $item ? 'sometimes' : 'required';

        $data = $request->validate([
            'name' => [$required, 'string', 'max:255'],
            'base_unit_id' => [$required, Rule::exists('units', 'id')->where('tenant_id', $tenantId)],
            'category_id' => ['sometimes', 'nullable', Rule::exists('categories', 'id')->where('tenant_id', $tenantId)],
            'sku' => ['sometimes', 'nullable', 'string', 'max:255', Rule::unique('inventory_items', 'sku')->where('tenant_id', $tenantId)->ignore($item?->id)],
            'track_expiry' => ['sometimes', 'boolean'],
            // Base units. Below this the stock screens flag the item as low;
            // zero means it never warns. Set from the stock screen, which is
            // where it is read.
            'reorder_level_base' => ['sometimes', 'numeric', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        // A code nobody typed is better than a blank one: it is what the stock
        // list, the count sheet and every search box look for.
        if (($data['sku'] ?? null) === null && ! empty($data['name'])) {
            $data['sku'] = $this->uniqueSku($data['name'], $item?->id);
        }

        return $data;
    }

    /**
     * A SKU from the item's name — FLOUR, FLOUR-2, FLOUR-3 …
     *
     * The screen derives the same code live as the name is typed, so what is
     * saved is what was shown unless that exact code is already taken.
     */
    public static function skuFrom(string $name): string
    {
        $slug = Str::upper(Str::slug($name, '-'));

        return $slug === '' ? 'ITEM' : Str::limit($slug, 24, '');
    }

    protected function uniqueSku(string $name, ?int $ignoreId = null): string
    {
        $base = self::skuFrom($name);
        $candidate = $base;
        $suffix = 1;

        while (
            InventoryItem::where('sku', $candidate)
                ->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))
                ->exists()
        ) {
            $suffix++;
            $candidate = "{$base}-{$suffix}";
        }

        return $candidate;
    }

    protected function payload(InventoryItem $i): array
    {
        return [
            'id' => $i->id,
            'name' => $i->name,
            'sku' => $i->sku,
            'category_id' => $i->category_id,
            'category' => $i->category?->name,
            'base_unit_id' => $i->base_unit_id,
            'base_unit' => $i->baseUnit?->code,
            'track_expiry' => $i->track_expiry,
            'allow_negative' => $i->allow_negative,
            'cost_per_base_unit' => (float) $i->cost_per_base_unit,
            // What it sells for lives on the batch that will be sold next.
            'selling_price' => $this->sellingPrices->get($i->id),
            // What the stock screens need to show a picked item's position
            // without a second round trip.
            'on_hand_base' => (float) $i->on_hand_base,
            'reorder_level_base' => (float) $i->reorder_level_base,
            'is_active' => $i->is_active,
        ];
    }
}
