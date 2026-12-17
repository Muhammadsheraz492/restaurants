<?php

namespace App\Http\Controllers\Api\V1\Pricing;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Combo;
use App\Models\ComboSlot;
use App\Models\ComboSlotOption;
use App\Models\MenuItemVariant;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\ComboService;
use App\Services\ImageStorageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Combos and their slots/options (req Phase 8). Slots and options are replaced
 * wholesale on save — a combo is defined as one shape, and a half-updated deal
 * would be sellable in an inconsistent state.
 */
class ComboController extends Controller
{
    public function __construct(protected ImageStorageService $images)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $query = Combo::with(['slots.options.variant.menuItem', 'category'])->orderBy('sort_order')->orderBy('name');

        if ($request->boolean('active_only')) {
            $query->where('is_active', true);
        }
        if ($request->filled('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }
        if ($request->filled('category_id')) {
            $query->where('category_id', (int) $request->query('category_id'));
        }
        if ($q = trim((string) $request->query('q'))) {
            $needle = mb_strtolower($q);
            $query->where(function ($sub) use ($needle) {
                $sub->whereRaw('LOWER(name) LIKE ?', ["%{$needle}%"])
                    ->orWhereRaw('LOWER(COALESCE(code, \'\')) LIKE ?', ["%{$needle}%"])
                    ->orWhereRaw('LOWER(COALESCE(description, \'\')) LIKE ?', ["%{$needle}%"]);
            });
        }

        $combos = $query->get();
        // Each combo's sales so the list can say how often it sold and what it
        // has brought in.
        $usage = $this->usageByCombo();

        return response()->json([
            'data' => $combos->map(fn (Combo $c) => array_merge(
                $this->payload($c),
                ['usage' => $this->usageFor($usage, $c->id)],
            ))->values(),
            // The builder needs the sellable variants to fill a slot with, and
            // the categories to file the combo under. They travel with this
            // screen's own payload so a role that may edit combos does not also
            // need catalogue permissions just to open the form.
            'meta' => [
                'variants' => $this->variantOptions(),
                'categories' => Category::orderBy('sort_order')->orderBy('name')->get(['id', 'name']),
                // Counted over EVERY combo, not the filtered list.
                'kpis' => [
                    'total' => $combos->count(),
                    'live' => $combos->where('is_active', true)->count(),
                    // Combos that have actually been sold, how many times, and
                    // what they have fetched — and saved the guest, compared
                    // with buying the components à la carte.
                    'used' => $usage->count(),
                    'sold' => (int) $usage->sum('sold'),
                    'revenue' => (int) $usage->sum('revenue'),
                    'giveaway' => (int) $usage->sum('giveaway'),
                ],
            ],
        ]);
    }

    /**
     * Every variant that can go in a combo slot, labelled the way a person
     * would say it: "Margherita Pizza (Large)".
     *
     * A slot option is a specific VARIANT, not an item — that is what lets a
     * combo resolve a recipe and a food cost when it is sold.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function variantOptions(): array
    {
        return MenuItemVariant::query()
            ->where('is_active', true)
            // Items switched off in the menu stay pickable: a deal can still
            // sell them (OrderService::findVariant) — e.g. a drink with no
            // tile of its own. Only a deleted item drops out.
            ->whereHas('menuItem')
            ->with('menuItem:id,name,category_id,is_active')
            ->get()
            ->sortBy(fn (MenuItemVariant $v) => [$v->menuItem?->name, $v->sort_order])
            ->map(fn (MenuItemVariant $v) => [
                'id' => $v->id,
                'label' => $v->menuItem?->name.' ('.$v->name.')'.($v->menuItem?->is_active ? '' : ' · hidden from menu'),
                'item' => $v->menuItem?->name,
                'variant' => $v->name,
                'category_id' => $v->menuItem?->category_id,
                'price' => $v->price->paisa,
            ])
            ->values()
            ->all();
    }

    public function show(Combo $combo): JsonResponse
    {
        $usage = $this->usageFor($this->usageByCombo($combo->id), $combo->id);

        return response()->json([
            'data' => array_merge($this->payload($combo), [
                'usage' => $usage,
                'recent_orders' => $this->recentComboOrders($combo),
            ]),
        ]);
    }
    public function preview(Request $request, Combo $combo, ComboService $combos): JsonResponse
    {
        $data = $request->validate([
            'quantity' => ['nullable', 'integer', 'min:1', 'max:99'],
            'choices' => ['required', 'array', 'min:1'],
            'choices.*.combo_slot_id' => ['required', 'integer'],
            'choices.*.menu_item_variant_id' => ['required', 'integer'],
        ]);

        try {
            $lines = $combos->buildLines($combo, $data['choices'], $data['quantity'] ?? 1);
        } catch (\RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['data' => $lines]);
    }

    /**
     * The last 20 orders that carried this deal, each with what was picked.
     */
    protected function recentComboOrders(Combo $combo)
    {
        $lines = OrderItem::where('combo_id', $combo->id)
            ->where('is_voided', false)
            ->with('order')
            ->latest('id')
            ->limit(60)
            ->get()
            ->filter(fn (OrderItem $i) => $i->order !== null);

        return $lines->groupBy('order_id')->map(function ($group) {
            /** @var OrderItem $first */
            $first = $group->first();

            return [
                'order_id' => $first->order_id,
                'order_number' => $first->order->order_number,
                'order_type' => $first->order->order_type,
                'status' => $first->order->status,
                'completed_at' => optional($first->order->completed_at)->toIso8601String(),
                'lines' => $group->count(),
                'quantity' => (int) $group->sum('quantity'),
                // What the guest was charged for the deal's components.
                'revenue' => (int) $group->sum('line_total'),
                // The gap between those components' menu prices and their
                // shares of the fixed price — what the deal saved the guest.
                'giveaway' => (int) $group->sum(fn (OrderItem $i) => $i->giveaway()),
                // What was actually picked, e.g. "2 Person Deal · …" lines.
                'components' => $group->map(fn (OrderItem $i) => trim((string) $i->name))
                    ->unique()
                    ->values()
                    ->all(),
            ];
        })
            ->values()
            ->sortByDesc('completed_at')
            ->values()
            ->take(20)
            ->values();
    }

    /**
     * What each combo has sold, over completed sales.
     *
     * One sale of a combo is several order lines (one per chosen component)
     * joined by combo_line_key, so "sold" counts distinct keys rather than
     * lines; lines saved before the key existed count as one sale each.
     *
     * @return \Illuminate\Support\Collection<int, array<string, mixed>>
     */
    protected function usageByCombo(?int $comboId = null)
    {
        $query = OrderItem::whereNotNull('combo_id')
            ->where('is_voided', false)
            ->whereHas('order', fn ($q) => $q->where('status', Order::STATUS_COMPLETED));

        if ($comboId !== null) {
            $query->where('combo_id', $comboId);
        }

        return $query->get()->groupBy('combo_id')->map(function ($group) {
            $keys = $group->pluck('combo_line_key')->filter()->unique();

            return [
                'orders' => $group->pluck('order_id')->unique()->count(),
                'sold' => $keys->count() ?: $group->count(),
                'quantity' => (int) $group->sum('quantity'),
                'revenue' => (int) $group->sum('line_total'),
                // The fixed price is shared across components, so the gap
                // between their menu prices and what was charged is what the
                // deal gave the guest — its honest cost.
                'giveaway' => (int) $group->sum(fn (OrderItem $i) => $i->giveaway()),
                'last_used_at' => optional($group->max('created_at'))->toIso8601String(),
            ];
        });
    }

    /** A combo that has never sold still reports a full set of zeroes. */
    protected function usageFor($usage, int $comboId): array
    {
        return $usage[$comboId] ?? [
            'orders' => 0,
            'sold' => 0,
            'quantity' => 0,
            'revenue' => 0,
            'giveaway' => 0,
            'last_used_at' => null,
        ];
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);

        $combo = DB::transaction(function () use ($data) {
            $combo = Combo::create(collect($data)->except('slots')->all());
            $this->syncSlots($combo, $data['slots'] ?? []);

            return $combo;
        });

        return response()->json(['data' => $this->payload($combo->fresh('slots.options'))], 201);
    }

    public function update(Request $request, Combo $combo): JsonResponse
    {
        $data = $this->validated($request, $combo);

        DB::transaction(function () use ($combo, $data) {
            // Drop the picture this save replaces, so superseded photos do not
            // accumulate on disk.
            if (array_key_exists('image', $data) && $data['image'] !== $combo->image) {
                $this->images->delete($combo->image);
            }

            $combo->update(collect($data)->except('slots')->all());

            if (array_key_exists('slots', $data)) {
                $this->syncSlots($combo, $data['slots']);
            }
        });

        return response()->json(['data' => $this->payload($combo->fresh('slots.options'))]);
    }

    public function destroy(Combo $combo): JsonResponse
    {
        if (DB::table('order_items')->where('combo_id', $combo->id)->exists()) {
            $combo->update(['is_active' => false]);

            return response()->json([
                'message' => 'Retired — this combo has been sold, so it has been switched off and kept for the records.',
                'retired' => true,
            ]);
        }

        $this->images->delete($combo->image);
        $combo->delete();

        return response()->json(['message' => 'Combo deleted.', 'retired' => false]);
    }

    protected function validated(Request $request, ?Combo $combo = null): array
    {
        $tenantId = $request->user()->tenant_id;

        // An untouched photo comes back as the path already stored. Accept it
        // as "no change" even if it predates the current path format, so
        // saving an edit form without touching the photo never fails on it.
        if ($combo && $combo->image !== null && $request->input('image') === $combo->image) {
            $request->offsetUnset('image');
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255',
                Rule::unique('combos', 'name')->where('tenant_id', $tenantId)->ignore($combo?->id)],
            'code' => ['nullable', 'string', 'max:50'],
            'description' => ['nullable', 'string', 'max:255'],
            // Path handed back by POST /uploads/image; null clears the photo.
            'image' => [
                'sometimes', 'nullable', 'string',
                // Only a path this app itself issued: the value is stored and
                // later turned into a URL, so a client must not be able to
                // point it anywhere it likes.
                'regex:/^(menu|combos)\/[A-Za-z0-9]+\.(jpg|jpeg|png|webp)$/i',
            ],
            'price' => ['required', 'integer', 'min:0'],
            'category_id' => ['nullable', Rule::exists('categories', 'id')->where('tenant_id', $tenantId)],
            'tax_id' => ['nullable', Rule::exists('taxes', 'id')->where('tenant_id', $tenantId)],
            'is_active' => ['boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:99999'],
            // A deal is its slots: a new one needs at least one.
            'slots' => [$combo ? 'sometimes' : 'required', 'array', 'min:1'],
            // Optional: when the form sends none, the heading is made from the items.
            'slots.*.name' => ['nullable', 'string', 'max:255'],
            'slots.*.min_choices' => ['nullable', 'integer', 'min:0', 'max:20'],
            'slots.*.max_choices' => ['nullable', 'integer', 'min:1', 'max:20'],
            // How many of the chosen item this slot yields — 2 for "two of the
            // same pizza" — so that does not have to be faked with two slots.
            'slots.*.quantity' => ['nullable', 'integer', 'min:1', 'max:50'],
            'slots.*.options' => ['required', 'array', 'min:1'],
            'slots.*.options.*.menu_item_variant_id' => ['required', Rule::exists('menu_item_variants', 'id')->where('tenant_id', $tenantId)],
            'slots.*.options.*.price_delta' => ['nullable', 'integer', 'min:0'],
        ], ['name.unique' => 'A combo with this name already exists (it may be switched off). Edit that one instead.',
            'slots.*.options.*.price_delta.min' => 'The upgrade must be 0 or more.',]);

        if (isset($validated['slots'])) {
            $validated['slots'] = $this->nameSlots($validated['slots']);
        }
        $this->assertSlotsMakeSense($validated['slots'] ?? []);
        $this->assertNoDuplicateOptions($validated['slots'] ?? []);
        $this->assertStaysPriced((int) $validated['price'], $validated['slots'] ?? $this->slotsOf($combo));

        return $validated;
    }

    /**
     * Each slot has to be orderable: at least as many picks allowed as are
     * required, and no more than it offers.
     *
     * @param  array<int, array<string, mixed>>  $slots
     */
    protected function assertSlotsMakeSense(array $slots): void
    {
        foreach ($slots as $i => $slot) {
            $name = trim((string) ($slot['name'] ?? ''));
            $min = (int) ($slot['min_choices'] ?? 1);
            $max = (int) ($slot['max_choices'] ?? 1);
            $offered = count($slot['options'] ?? []);

            if ($min > $max) {
                throw ValidationException::withMessages([
                    "slots.$i.min_choices" => "The {$name} slot asks for at least {$min} picks but allows only {$max}.",
                ]);
            }
            if ($max > $offered) {
                throw ValidationException::withMessages([
                    "slots.$i.max_choices" => "The {$name} slot allows {$max} picks but offers only {$offered} option(s).",
                ]);
            }
        }
    }

    /**
     * A slot with no name gets a heading made from what it offers: the one
     * item's name, or "Choose N of: A, B, C" when the guest picks.
     *
     * @param  array<int, array<string, mixed>>  $slots
     * @return array<int, array<string, mixed>>
     */
    protected function nameSlots(array $slots): array
    {
        $ids = collect($slots)->flatMap(fn ($slot) => array_column($slot['options'] ?? [], 'menu_item_variant_id'));
        $variants = MenuItemVariant::with('menuItem:id,name')->whereIn('id', $ids)->get()->keyBy('id');

        foreach ($slots as $i => $slot) {
            if (trim((string) ($slot['name'] ?? '')) !== '') {
                continue;
            }
            $labels = collect($slot['options'] ?? [])->map(function ($o) use ($variants) {
                $v = $variants[$o['menu_item_variant_id']] ?? null;

                return $v ? trim(($v->menuItem?->name ?? '').' ('.$v->name.')') : null;
            })->filter()->unique()->values();

            $slots[$i]['name'] = $labels->count() <= 1
                ? (string) ($labels->first() ?? 'Item')
                : 'Choose '.max(1, (int) ($slot['max_choices'] ?? 1)).' of: '.$labels->implode(', ');
            $slots[$i]['name'] = mb_substr($slots[$i]['name'], 0, 255);
        }

        return $slots;
    }

    /**
     * The same variant twice in one slot means "pick one of these two identical
     * things", which is never what somebody means — they mean two of the item.
     * Caught here because the resulting combo looks right in the builder and
     * only reveals itself as a single line on the kitchen screen.
     *
     * @param  array<int, array<string, mixed>>  $slots
     */
    protected function assertNoDuplicateOptions(array $slots): void
    {
        foreach ($slots as $i => $slot) {
            $ids = array_column($slot['options'] ?? [], 'menu_item_variant_id');

            if (count($ids) !== count(array_unique($ids))) {
                throw ValidationException::withMessages([
                    "slots.{$i}.options" => 'The same item is listed twice in "'.($slot['name'] ?? 'this slot')
                        .'". Options are alternatives to choose BETWEEN — to include two of an item, '
                        .'set that slot\'s quantity to 2 instead.',
                ]);
            }
        }
    }

    protected function assertStaysPriced(int $price, array $slots): void
    {
        if ($price <= 0) {
            return;
        }

        $worst = $price;

        foreach ($slots as $slot) {
            $cheapest = min(0, ...array_map(fn ($o) => (int) ($o['price_delta'] ?? 0), $slot['options'] ?? [[]]));
            $picks = max((int) ($slot['max_choices'] ?? 1), (int) ($slot['min_choices'] ?? 1));
            $worst += $cheapest * $picks * max(1, (int) ($slot['quantity'] ?? 1));
        }

        if ($worst <= 0) {
            throw ValidationException::withMessages([
                'slots' => sprintf(
                    'With the cheapest options chosen this combo would cost Rs %s. Reduce the discounts on the options so it stays above zero.',
                    number_format($worst / 100, 2),
                ),
            ]);
        }
    }

    /** A saved combo's slots in the shape the request uses, for an update that leaves them alone. */
    protected function slotsOf(?Combo $combo): array
    {
        if (! $combo) {
            return [];
        }

        return $combo->loadMissing('slots.options')->slots->map(fn ($slot) => [
            'min_choices' => $slot->min_choices,
            'max_choices' => $slot->max_choices,
            'quantity' => $slot->quantity,
            'options' => $slot->options->map(fn ($o) => ['price_delta' => (int) $o->price_delta])->all(),
        ])->all();
    }

    protected function syncSlots(Combo $combo, array $slots): void
    {
        $combo->slots()->delete();

        foreach ($slots as $i => $slot) {
            /** @var ComboSlot $row */
            $attributes = [
                'tenant_id' => $combo->tenant_id,
                'name' => $slot['name'],
                'min_choices' => $slot['min_choices'] ?? 1,
                'max_choices' => max((int) ($slot['max_choices'] ?? 1), (int) ($slot['min_choices'] ?? 1)),
                'sort_order' => $i,
            ];

            // Slot quantity arrived in a later migration. Saving a combo must
            // not blow up on a database that has not run it yet — the field is
            // simply ignored until the column exists.
            if (Schema::hasColumn('combo_slots', 'quantity')) {
                $attributes['quantity'] = max(1, (int) ($slot['quantity'] ?? 1));
            }

            $row = $combo->slots()->create($attributes);

            foreach ($slot['options'] ?? [] as $j => $option) {
                $row->options()->create([
                    'tenant_id' => $combo->tenant_id,
                    'menu_item_variant_id' => $option['menu_item_variant_id'],
                    'price_delta' => $option['price_delta'] ?? 0,
                    'sort_order' => $j,
                ]);
            }
        }
    }

    protected function payload(Combo $c): array
    {
        $c->loadMissing(['slots.options.variant.menuItem', 'category']);

        return [
            'id' => $c->id,
            'name' => $c->name,
            'code' => $c->code,
            'description' => $c->description,
            'image' => $c->image,
            'image_url' => $this->images->url($c->image),
            'price' => (int) $c->price,
            'category_id' => $c->category_id,
            'category' => $c->category?->name,
            'tax_id' => $c->tax_id,
            'is_active' => (bool) $c->is_active,
            'sort_order' => (int) $c->sort_order,
            'slots' => $c->slots->map(fn (ComboSlot $s) => [
                'id' => $s->id,
                'name' => $s->name,
                'min_choices' => (int) $s->min_choices,
                'max_choices' => (int) $s->max_choices,
                'quantity' => (int) ($s->quantity ?? 1),
                'options' => $s->options->map(fn (ComboSlotOption $o) => [
                    'id' => $o->id,
                    'menu_item_variant_id' => $o->menu_item_variant_id,
                    'name' => trim(($o->variant?->menuItem?->name ?? 'Item').' ('.($o->variant?->name ?? '').')'),
                    'price' => (int) ($o->variant?->price->paisa ?? 0),
                    'price_delta' => (int) $o->price_delta,
                ])->values()->all(),
            ])->values()->all(),
        ];
    }
}