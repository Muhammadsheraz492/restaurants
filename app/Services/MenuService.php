<?php

namespace App\Services;

use App\Models\Category;
use App\Models\MenuItem;
use App\Models\ModifierGroup;
use App\Models\Tax;
use App\Models\Tenant;
use App\Services\ImageStorageService;
use Illuminate\Support\Facades\Cache;

/**
 * Builds and caches the customer-facing menu payload — one Redis entry per
 * tenant, rebuilt lazily and flushed on any catalogue write. This is what the
 * cashier/self-order clients consume via GET /api/v1/menu.
 */
class MenuService
{
    public function __construct(protected ImageStorageService $images)
    {
    }

    /** @return array<string,mixed> */
    public function forTenant(Tenant $tenant): array
    {
        return Cache::rememberForever($this->key($tenant->id), fn () => $this->build());
    }

    public function flush(int $tenantId): void
    {
        Cache::forget($this->key($tenantId));
    }

    protected function key(int $tenantId): string
    {
        // Bump this whenever the menu payload rules change so an old cached
        // terminal menu cannot keep showing add-ons on the wrong products.
        return "menu:v3:{$tenantId}";
    }

    /** @return array<string,mixed> */
    protected function build(): array
    {
        $items = MenuItem::query()
            ->where('is_active', true)
            ->with([
                'variants' => fn ($q) => $q->where('is_active', true)->orderBy('sort_order'),
                'tax',
                // A group with no active options is not an add-on at the till.
                // Keep it out of the relation so it cannot create an empty
                // add-on section on an item.
                'modifierGroups' => fn ($q) => $q
                    ->where('modifier_groups.is_active', true)
                    ->wherePivot('is_enabled', true)
                    ->whereHas('modifiers', fn ($m) => $m->where('is_active', true)),
                'modifierGroups.modifiers' => fn ($q) => $q->where('is_active', true)->orderBy('sort_order'),
            ])
            ->orderBy('sort_order')
            ->get()
            ->groupBy('category_id');

        $categories = Category::where('is_active', true)
            ->orderBy('sort_order')
            ->get()
            ->map(fn (Category $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'parent_id' => $c->parent_id,
                'items' => ($items[$c->id] ?? collect())->map(fn (MenuItem $i) => $this->item($i))->values(),
            ])
            ->filter(fn (array $c) => $c['items']->isNotEmpty())
            ->values();

        return [
            'generated_at' => now()->toIso8601String(),
            'rounding_increment' => (int) config('pos.rounding_increment', 0),
            'taxes' => Tax::where('is_active', true)->get()->map(fn (Tax $t) => [
                'id' => $t->id,
                'name' => $t->name,
                'rate' => (float) $t->rate,
                'is_inclusive' => $t->is_inclusive,
            ])->values(),
            'categories' => $categories,
            // Items with no category, still sellable.
            'uncategorized' => ($items[null] ?? collect())->map(fn (MenuItem $i) => $this->item($i))->values(),
        ];
    }

    /** @return array<string,mixed> */
    protected function item(MenuItem $i): array
    {
        return [
            'id' => $i->id,
            'name' => $i->name,
            'description' => $i->description,
            'image_url' => $this->images->url($i->image),
            'is_available' => $i->is_available,
            'allows_half_and_half' => $i->allows_half_and_half,
            'tax_id' => $i->tax_id,
            'variants' => $i->variants->map(fn ($v) => [
                'id' => $v->id,
                'name' => $v->name,
                'price' => $v->price->paisa,
                'is_default' => $v->is_default,
            ])->values(),
            'modifier_groups' => $this->groupsFor($i),
        ];
    }

    /**
     * Only groups attached to this exact product are offered at the till.
     *
     * The database still carries the historical `applies_to_all` column for
     * compatibility, but it must not make an add-on appear on unrelated
     * products. Product editing is the single source of truth for assignment.
     *
     * @return \Illuminate\Support\Collection<int,array<string,mixed>>
     */
    protected function groupsFor(MenuItem $i)
    {
        return $i->modifierGroups->map(fn ($g) => $this->group(
            $g,
            (int) $g->pivot->min_selections,
            $g->pivot->max_selections !== null ? (int) $g->pivot->max_selections : null,
            (bool) $g->pivot->is_required,
        ))->values();
    }

    /** @return array<string,mixed> */
    protected function group(ModifierGroup $g, int $min, ?int $max, bool $required): array
    {
        return [
            'id' => $g->id,
            'name' => $g->name,
            'selection_type' => $g->selection_type,
            'min_selections' => $min,
            'max_selections' => $max,
            'is_required' => $required,
            'modifiers' => $g->modifiers->map(fn ($m) => [
                'id' => $m->id,
                'name' => $m->name,
                'price_delta' => $m->price_delta->paisa,
                'is_default' => $m->is_default,
            ])->values(),
        ];
    }
}