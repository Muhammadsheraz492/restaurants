<?php

namespace App\Http\Controllers\Api\V1\Catalogue;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\V1\Catalogue\Concerns\FlushesMenuCache;
use App\Models\Tax;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class TaxController extends Controller
{
    use FlushesMenuCache;

    public function index(Request $request): JsonResponse
    {
        $taxes = Tax::withCount(['menuItems', 'combos'])->orderBy('name')->get();

        $visible = $taxes;

        if ($type = $request->query('type')) {
            $visible = $visible->where('is_inclusive', $type === 'inclusive')->values();
        }
        if ($request->filled('is_active')) {
            $visible = $visible->where('is_active', $request->boolean('is_active'))->values();
        }
        if ($q = trim((string) $request->query('q'))) {
            $needle = mb_strtolower($q);
            $visible = $visible->filter(fn (Tax $t) => str_contains(mb_strtolower($t->name), $needle))->values();
        }

        return response()->json([
            'data' => $visible->map(fn (Tax $t) => $this->payload($t))->values(),
            'meta' => [
                // Counted over EVERY tax, not the filtered page.
                'kpis' => [
                    'total' => $taxes->count(),
                    'active' => $taxes->where('is_active', true)->count(),
                    'inclusive' => $taxes->where('is_inclusive', true)->count(),
                    'in_use' => $taxes->filter(
                        fn (Tax $t) => ($t->menu_items_count + $t->combos_count) > 0,
                    )->count(),
                ],
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $tax = Tax::create($this->validateData($request))->refresh();
        $this->flushMenu();

        return response()->json(['data' => $this->payload($tax)], 201);
    }

    public function update(Request $request, Tax $tax): JsonResponse
    {
        $tax->update($this->validateData($request, $tax));
        $this->flushMenu();

        return response()->json(['data' => $this->payload($tax)]);
    }

    public function destroy(Tax $tax): JsonResponse
    {
        $used = $tax->usageCount();

        if ($used > 0) {
            throw ValidationException::withMessages([
                'tax' => "{$used} item".($used === 1 ? '' : 's').' still charge'.($used === 1 ? 's' : '')
                    .' this tax. Move them to another rate, or deactivate this one instead.',
            ]);
        }

        $tax->delete();
        $this->flushMenu();

        return response()->json(['message' => 'Tax deleted.']);
    }

    protected function validateData(Request $request, ?Tax $tax = null): array
    {
        $required = $tax ? 'sometimes' : 'required';

        return $request->validate([
            'name' => [$required, 'string', 'max:255',
                Rule::unique('taxes', 'name')->where('tenant_id', $request->user()->tenant_id)->ignore($tax?->id)],
            'rate' => [$required, 'numeric', 'min:0', 'max:100'],
            'is_inclusive' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ], ['name.unique' => 'A tax with this name already exists.']);
    }

    protected function payload(Tax $t): array
    {
        return [
            'id' => $t->id,
            'name' => $t->name,
            'rate' => (float) $t->rate,
            'rate_label' => $t->rateLabel(),
            'is_inclusive' => $t->is_inclusive,
            'is_active' => $t->is_active,
            'menu_items_count' => $t->menu_items_count ?? 0,
            'combos_count' => $t->combos_count ?? 0,
            'usage_count' => ($t->menu_items_count ?? 0) + ($t->combos_count ?? 0),
        ];
    }
}