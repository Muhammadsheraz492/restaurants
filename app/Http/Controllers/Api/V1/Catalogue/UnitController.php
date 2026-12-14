<?php

namespace App\Http\Controllers\Api\V1\Catalogue;

use App\Http\Controllers\Controller;
use App\Models\GoodsReceiptLine;
use App\Models\InventoryItem;
use App\Models\PurchaseOrderLine;
use App\Models\RecipeLine;
use App\Models\Unit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class UnitController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $units = Unit::with('baseUnit')
            ->withCount(['derivedUnits', 'inventoryItems'])
            ->orderBy('dimension')
            // A base sorts above the units built from it.
            ->orderByDesc('is_base')
            ->orderBy('name')
            ->get();

        $visible = $units;

        if ($dimension = $request->query('dimension')) {
            $visible = $visible->where('dimension', $dimension)->values();
        }
        if ($kind = $request->query('kind')) {
            $visible = $visible->where('is_base', $kind === 'base')->values();
        }
        if ($request->filled('is_active')) {
            $visible = $visible->where('is_active', $request->boolean('is_active'))->values();
        }
        if ($q = trim((string) $request->query('q'))) {
            $needle = mb_strtolower($q);
            $visible = $visible->filter(fn (Unit $u) => str_contains(
                mb_strtolower($u->name.' '.$u->code.' '.$u->dimensionLabel()),
                $needle,
            ))->values();
        }

        return response()->json([
            'data' => $visible->map(fn (Unit $u) => $this->payload($u))->values(),
            'meta' => [
                'dimensions' => Unit::DIMENSIONS,
                // Only a base unit can be built on, so the form offers these.
                'base_units' => $units->where('is_base', true)->map(fn (Unit $u) => [
                    'id' => $u->id,
                    'name' => $u->name,
                    'code' => $u->code,
                    'dimension' => $u->dimension,
                ])->values(),
                // Counted over EVERY unit, not the filtered page.
                'kpis' => [
                    'total' => $units->count(),
                    'base' => $units->where('is_base', true)->count(),
                    'derived' => $units->where('is_base', false)->count(),
                    'in_use' => $units->where('inventory_items_count', '>', 0)->count(),
                ],
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $unit = Unit::create($this->validateData($request))->refresh();

        return response()->json(['data' => $this->payload($unit->load('baseUnit'))], 201);
    }

    public function update(Request $request, Unit $unit): JsonResponse
    {
        $data = $this->validateData($request, $unit);

        // A base with units built on it cannot stop being a base — every one
        // of them would be left measuring against nothing.
        if ($unit->isBase() && ($data['is_base'] ?? true) === false && $unit->derivedUnits()->exists()) {
            throw ValidationException::withMessages([
                'is_base' => 'Other units are built on this one. Move them to another base first.',
            ]);
        }

        $unit->update($data);

        // Units built on this base measure the same thing it does.
        if ($unit->isBase()) {
            Unit::where('base_unit_id', $unit->id)->update(['dimension' => $unit->dimension]);
        }

        return response()->json(['data' => $this->payload($unit->fresh('baseUnit'))]);
    }

    public function destroy(Unit $unit): JsonResponse
    {
        if ($unit->derivedUnits()->exists()) {
            throw ValidationException::withMessages([
                'unit' => 'Other units are built on this one. Delete or move them first.',
            ]);
        }

        if ($this->usageCount($unit) > 0) {
            throw ValidationException::withMessages([
                'unit' => 'This unit is in use on items or documents. Deactivate it instead of deleting it.',
            ]);
        }

        $unit->delete();

        return response()->json(['message' => 'Unit deleted.']);
    }

    protected function validateData(Request $request, ?Unit $unit = null): array
    {
        $tenantId = $request->user()->tenant_id;
        $required = $unit ? 'sometimes' : 'required';

        $data = $request->validate([
            'name' => [$required, 'string', 'max:255'],
            'code' => [$required, 'string', 'max:32', Rule::unique('units', 'code')->where('tenant_id', $tenantId)->ignore($unit?->id)],
            'dimension' => ['sometimes', Rule::in(array_keys(Unit::DIMENSIONS))],
            'is_base' => ['sometimes', 'boolean'],
            'base_unit_id' => ['sometimes', 'nullable', Rule::exists('units', 'id')->where('tenant_id', $tenantId)],
            'conversion_factor' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $isBase = array_key_exists('is_base', $data)
            ? (bool) $data['is_base']
            : ($unit?->isBase() ?? true);

        if ($isBase) {
            $dimension = $data['dimension'] ?? $unit?->dimension ?? Unit::DIMENSION_COUNT;
            $other = Unit::where('is_base', true)->where('dimension', $dimension)
                ->when($unit, fn ($q) => $q->whereKeyNot($unit->id))->first();
            if ($other) {
                throw ValidationException::withMessages([
                    'is_base' => (Unit::DIMENSIONS[$dimension] ?? ucfirst($dimension))." already has a base unit ({$other->name}). Build this one on it instead.",
                ]);
            }

            // A base converts to nothing and is worth one of itself.
            return array_merge($data, [
                'is_base' => true,
                'base_unit_id' => null,
                'conversion_factor' => 1,
                'dimension' => $dimension,
            ]);
        }

        $baseId = $data['base_unit_id'] ?? $unit?->base_unit_id;
        $base = $baseId ? Unit::find($baseId) : null;

        if (! $base || ! $base->isBase()) {
            throw ValidationException::withMessages([
                'base_unit_id' => 'Pick the base unit this one is made from.',
            ]);
        }

        if ($unit && (int) $base->id === (int) $unit->id) {
            throw ValidationException::withMessages([
                'base_unit_id' => 'A unit cannot be built on itself.',
            ]);
        }

        $factor = $data['conversion_factor'] ?? $unit?->conversion_factor;

        if (! $factor || (float) $factor <= 0) {
            throw ValidationException::withMessages([
                'conversion_factor' => "Say how many {$base->code} make one of these.",
            ]);
        }

        return array_merge($data, [
            'is_base' => false,
            'base_unit_id' => $base->id,
            'conversion_factor' => (float) $factor,
            // A derived unit measures whatever its base measures.
            'dimension' => $base->dimension,
        ]);
    }

    /** Everywhere a unit is spoken for. Nothing in use may be deleted. */
    protected function usageCount(Unit $unit): int
    {
        return InventoryItem::where('base_unit_id', $unit->id)->count()
            + RecipeLine::where('unit_id', $unit->id)->count()
            + PurchaseOrderLine::where('unit_id', $unit->id)->count()
            + GoodsReceiptLine::where('unit_id', $unit->id)->count();
    }

    protected function payload(Unit $unit): array
    {
        return [
            'id' => $unit->id,
            'name' => $unit->name,
            'code' => $unit->code,
            'dimension' => $unit->dimension,
            'dimension_label' => $unit->dimensionLabel(),
            'is_base' => $unit->is_base,
            'is_active' => $unit->is_active,
            'base_unit_id' => $unit->base_unit_id,
            'base_unit' => $unit->baseUnit?->code,
            'conversion_factor' => $unit->factor(),
            'conversion_label' => $unit->conversionLabel(),
            'derived_units_count' => $unit->derived_units_count ?? 0,
            'inventory_items_count' => $unit->inventory_items_count ?? 0,
        ];
    }
}