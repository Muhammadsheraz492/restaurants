<?php

namespace App\Http\Controllers\Api\V1\Catalogue;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\V1\Catalogue\Concerns\FlushesMenuCache;
use App\Models\MenuItem;
use App\Models\ModifierGroup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ModifierGroupController extends Controller
{
    use FlushesMenuCache;

    public function index(Request $request): JsonResponse
    {
        $groups = ModifierGroup::with(['modifiers', 'menuItems:id,name'])->orderBy('name')->get();

        $visible = $groups;

        if ($type = $request->query('selection_type')) {
            $visible = $visible->where('selection_type', $type)->values();
        }
        if ($request->filled('is_active')) {
            $visible = $visible->where('is_active', $request->boolean('is_active'))->values();
        }
        if ($applies = $request->query('applies_to')) {
            $visible = $visible->filter(fn (ModifierGroup $g) => match ($applies) {
                'all' => (bool) $g->applies_to_all,
                'some' => ! $g->applies_to_all && $g->menuItems->isNotEmpty(),
                'none' => ! $g->applies_to_all && $g->menuItems->isEmpty(),
                default => true,
            })->values();
        }
        if ($q = trim((string) $request->query('q'))) {
            $needle = mb_strtolower($q);
            // Searching an option's name finds the group it belongs to — that
            // is how people look for "extra cheese", not for "Add-ons".
            $visible = $visible->filter(fn (ModifierGroup $g) => str_contains(
                mb_strtolower($g->name.' '.$g->modifiers->pluck('name')->implode(' ')),
                $needle,
            ))->values();
        }

        return response()->json([
            'data' => $visible->map(fn (ModifierGroup $g) => $this->payload($g))->values(),
            'meta' => [
                'selection_types' => ['single' => 'Choose one', 'multiple' => 'Choose many'],
                // Counted over EVERY group, not the filtered page.
                'kpis' => [
                    'total' => $groups->count(),
                    'active' => $groups->where('is_active', true)->count(),
                    'options' => (int) $groups->sum(fn (ModifierGroup $g) => $g->modifiers->count()),
                    // A group nothing offers is one somebody built and forgot
                    // to attach — it shows up nowhere at the till.
                    'unassigned' => $groups->filter(
                        fn (ModifierGroup $g) => ! $g->applies_to_all && $g->menuItems->isEmpty(),
                    )->count(),
                ],
            ],
        ]);
    }

    public function show(ModifierGroup $modifierGroup): JsonResponse
    {
        return response()->json(['data' => $this->payload($modifierGroup->load(['modifiers', 'menuItems:id,name']))]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validateData($request);

        $group = DB::transaction(function () use ($data) {
            $group = ModifierGroup::create([
                'name' => $data['name'],
                'selection_type' => $data['selection_type'],
                // Add-on assignment is product-scoped. Keep the legacy column
                // false so a group can never silently leak onto every item.
                'applies_to_all' => false,
                'is_active' => $data['is_active'] ?? true,
            ]);
            $this->syncModifiers($group, $data['modifiers'] ?? []);
            $this->syncMenuItems($group, $data);

            return $group;
        });

        $this->flushMenu();

        return response()->json(['data' => $this->payload($group->load(['modifiers', 'menuItems:id,name']))], 201);
    }

    public function update(Request $request, ModifierGroup $modifierGroup): JsonResponse
    {
        $data = $this->validateData($request, $modifierGroup);

        DB::transaction(function () use ($modifierGroup, $data) {
            $modifierGroup->update([
                'name' => $data['name'] ?? $modifierGroup->name,
                'selection_type' => $data['selection_type'] ?? $modifierGroup->selection_type,
                // The old all-products flag is retained in the schema for
                // compatibility, but is no longer a source of assignment.
                'applies_to_all' => false,
                'is_active' => $data['is_active'] ?? $modifierGroup->is_active,
            ]);

            if (array_key_exists('modifiers', $data)) {
                $this->syncModifiers($modifierGroup, $data['modifiers']);
            }
            $this->syncMenuItems($modifierGroup, $data);
        });

        $this->flushMenu();

        return response()->json(['data' => $this->payload($modifierGroup->fresh(['modifiers', 'menuItems:id,name']))]);
    }

    public function destroy(ModifierGroup $modifierGroup): JsonResponse
    {
        $modifierGroup->delete();
        $this->flushMenu();

        return response()->json(['message' => 'Modifier group deleted.']);
    }

    /** Upsert the group's modifiers, deleting any not present in the payload. */
    protected function syncModifiers(ModifierGroup $group, array $modifiers): void
    {
        $keptIds = [];
        foreach ($modifiers as $i => $m) {
            $attrs = [
                'name' => $m['name'],
                'price_delta' => (int) ($m['price_delta'] ?? 0),
                'is_default' => (bool) ($m['is_default'] ?? false),
                'is_active' => (bool) ($m['is_active'] ?? true),
                'sort_order' => $m['sort_order'] ?? $i,
            ];

            if (! empty($m['id'])) {
                $mod = $group->modifiers()->whereKey($m['id'])->first();
                if ($mod) {
                    $mod->update($attrs);
                    $keptIds[] = $mod->id;
                    continue;
                }
            }
            $mod = $group->modifiers()->create($attrs);
            $keptIds[] = $mod->id;
        }

        $group->modifiers()->whereNotIn('id', $keptIds ?: [0])->delete();
    }

    /**
     * Attach the group to the chosen products. A group marked "apply to all"
     * keeps no pivot rows at all — the menu builder hands it to every product —
     * so switching that flag on clears the explicit list.
     */
    protected function syncMenuItems(ModifierGroup $group, array $data): void
    {
        if (! array_key_exists('menu_item_ids', $data)) {
            return;
        }

        // Only products of this tenant can be attached; the global scope on
        // MenuItem does the filtering for us.
        $ids = MenuItem::whereIn('id', $data['menu_item_ids'])->pluck('id');

        // Selecting a product in the assignment screen also turns the group
        // back on for that product. The item editor can disable it without
        // deleting this assignment.
        $group->menuItems()->syncWithPivotValues($ids, [
            'tenant_id' => $group->tenant_id,
            'is_enabled' => true,
        ], true);
    }

    protected function validateData(Request $request, ?ModifierGroup $group = null): array
    {
        $required = $group ? 'sometimes' : 'required';

        // A group with no options is never shown at the till, so it is not
        // worth saving: creating one needs at least one option, and an edit
        // that sends the list may not empty it.
        $data = $request->validate([
            'name' => [$required, 'string', 'max:255',
                Rule::unique('modifier_groups', 'name')->where('tenant_id', $request->user()->tenant_id)->ignore($group?->id)],
            'selection_type' => [$required, Rule::in([ModifierGroup::SELECTION_SINGLE, ModifierGroup::SELECTION_MULTIPLE])],
            'applies_to_all' => ['sometimes', 'boolean'],
            'menu_item_ids' => ['sometimes', 'array'],
            'menu_item_ids.*' => ['integer', Rule::exists('menu_items', 'id')->where('tenant_id', $request->user()->tenant_id)],
            'is_active' => ['sometimes', 'boolean'],
            'modifiers' => [$required, 'array', 'min:1'],
            'modifiers.*.id' => ['sometimes', 'nullable', 'integer'],
            'modifiers.*.name' => ['required', 'string', 'max:255', 'distinct:ignore_case'],
            'modifiers.*.price_delta' => ['sometimes', 'integer', 'min:0'],
            'modifiers.*.is_default' => ['sometimes', 'boolean'],
            'modifiers.*.is_active' => ['sometimes', 'boolean'],
            'modifiers.*.sort_order' => ['sometimes', 'integer', 'min:0', 'max:99999'],
        ], [
            'modifiers.required' => 'Add at least one option before saving the group.',
            'modifiers.min' => 'Add at least one option before saving the group.',
            'modifiers.*.name.required' => 'Every option needs a name.',
            'modifiers.*.name.distinct' => 'Two options have the same name. Give each option its own name.',
            'name.unique' => 'A modifier group with this name already exists.',
        ]);

        $type = $data['selection_type'] ?? $group?->selection_type;
        $defaults = collect($data['modifiers'] ?? [])->filter(fn ($m) => ! empty($m['is_default']))->count();
        if ($type === ModifierGroup::SELECTION_SINGLE && $defaults > 1) {
            throw ValidationException::withMessages([
                'modifiers' => 'A "choose one" group can have only one default option.',
            ]);
        }

        return $data;
    }

    protected function payload(ModifierGroup $g): array
    {
        return [
            'id' => $g->id,
            'name' => $g->name,
            'selection_type' => $g->selection_type,
            'applies_to_all' => (bool) $g->applies_to_all,
            'menu_item_ids' => $g->relationLoaded('menuItems') ? $g->menuItems->pluck('id')->values() : [],
            'menu_items' => $g->relationLoaded('menuItems')
                ? $g->menuItems->map(fn ($i) => ['id' => $i->id, 'name' => $i->name])->values()
                : [],
            'is_active' => $g->is_active,
            'modifiers_count' => $g->modifiers->count(),
            'menu_items_count' => $g->relationLoaded('menuItems') ? $g->menuItems->count() : 0,
            'active_modifiers_count' => $g->modifiers->where('is_active', true)->count(),
            'modifiers' => $g->modifiers->map(fn ($m) => [
                'id' => $m->id,
                'name' => $m->name,
                'price_delta' => $m->price_delta->paisa,
                'is_default' => $m->is_default,
                'is_active' => $m->is_active,
                'sort_order' => $m->sort_order,
            ])->values(),
        ];
    }
}