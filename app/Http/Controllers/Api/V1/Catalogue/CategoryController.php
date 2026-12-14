<?php

namespace App\Http\Controllers\Api\V1\Catalogue;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\V1\Catalogue\Concerns\FlushesMenuCache;
use App\Models\Category;
use App\Models\Combo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CategoryController extends Controller
{
    use FlushesMenuCache;

    public function index(Request $request): JsonResponse
    {
        $categories = Category::with('parent')
            ->withCount(['menuItems', 'inventoryItems', 'children', 'combos'])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        $visible = $categories;

        if ($request->filled('is_active')) {
            $visible = $visible->where('is_active', $request->boolean('is_active'))->values();
        }
        if ($level = $request->query('level')) {
            $visible = $visible->filter(
                fn (Category $c) => $level === 'top' ? $c->parent_id === null : $c->parent_id !== null,
            )->values();
        }
        if ($parentId = $request->query('parent_id')) {
            $visible = $visible->where('parent_id', (int) $parentId)->values();
        }
        if ($q = trim((string) $request->query('q'))) {
            $needle = mb_strtolower($q);
            $visible = $visible->filter(fn (Category $c) => str_contains(
                mb_strtolower($c->name.' '.($c->parent?->name ?? '')),
                $needle,
            ))->values();
        }

        return response()->json([
            'data' => $visible->map(fn (Category $c) => $this->payload($c))->values(),
            'meta' => [
                // Every category, so the parent picker and the counts do not
                // shrink to whatever the filter happens to show.
                'parents' => $categories->map(fn (Category $c) => [
                    'id' => $c->id,
                    'name' => $c->name,
                    'parent_id' => $c->parent_id,
                ])->values(),
                'kpis' => [
                    'total' => $categories->count(),
                    'active' => $categories->where('is_active', true)->count(),
                    'top_level' => $categories->whereNull('parent_id')->count(),
                    // A category nothing is filed under is one somebody meant
                    // to use and forgot.
                    'empty' => $categories->filter(
                        fn (Category $c) => ($c->menu_items_count + $c->inventory_items_count
                            + $c->children_count + $c->combos_count) === 0,
                    )->count(),
                ],
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $category = Category::create($this->validateData($request))->refresh();
        $this->flushMenu();

        return response()->json(['data' => $this->payload($category)], 201);
    }

    public function update(Request $request, Category $category): JsonResponse
    {
        $category->update($this->validateData($request, $category));
        $this->flushMenu();

        return response()->json(['data' => $this->payload($category)]);
    }

    /**
     * A category is only deleted once it is empty.
     *
     * Every column pointing at a category is nullOnDelete, so deleting a full
     * one used to succeed silently and quietly orphan everything filed under
     * it — menu items and ingredients losing their category, sub-categories
     * being promoted to the top level, combos losing the group they sell in.
     * Nothing errored, and nobody found out until a screen looked wrong.
     */
    public function destroy(Category $category): JsonResponse
    {
        $blockers = $this->blockers($category);

        if ($blockers !== []) {
            throw ValidationException::withMessages([
                'category' => 'Move or delete its '.$this->readableList($blockers).' first.',
            ]);
        }

        $category->delete();
        $this->flushMenu();

        return response()->json(['message' => 'Category deleted.']);
    }

    /**
     * What is still filed under a category, as countable phrases.
     *
     * @return list<string>
     */
    protected function blockers(Category $category): array
    {
        $counts = [
            'sub-category' => $category->children()->count(),
            'menu item' => $category->menuItems()->count(),
            'inventory item' => $category->inventoryItems()->count(),
            'combo' => Combo::where('category_id', $category->id)->count(),
        ];

        $blockers = [];

        foreach ($counts as $noun => $count) {
            if ($count > 0) {
                $blockers[] = $count.' '.($count === 1 ? $noun : Str::plural($noun));
            }
        }

        return $blockers;
    }

    /** "2 menu items and 1 sub-category" — a sentence, not a list dump. */
    protected function readableList(array $parts): string
    {
        if (count($parts) === 1) {
            return $parts[0];
        }

        $last = array_pop($parts);

        return implode(', ', $parts).' and '.$last;
    }

    protected function validateData(Request $request, ?Category $category = null): array
    {
        $required = $category ? 'sometimes' : 'required';

        $data = $request->validate([
            'name' => [$required, 'string', 'max:255',
                Rule::unique('categories', 'name')->where('tenant_id', $request->user()->tenant_id)->ignore($category?->id)],
            'parent_id' => ['sometimes', 'nullable', Rule::exists('categories', 'id')->where('tenant_id', $request->user()->tenant_id)],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:99999'],
            'is_active' => ['sometimes', 'boolean'],
        ], ['name.unique' => 'A category with this name already exists.']);

        if (! empty($data['parent_id'])) {
            $this->assertTwoLevels((int) $data['parent_id'], $category);
        }

        return $data;
    }

    /**
     * Categories go exactly TWO levels deep — a group, and the things in it.
     *
     * Any deeper and a menu stops being something a person can hold in their
     * head: a third level has to be drawn somewhere, and every screen that
     * lists categories then has to decide how far down to walk.
     */
    protected function assertTwoLevels(int $parentId, ?Category $category): void
    {
        if ($category && $parentId === (int) $category->id) {
            throw ValidationException::withMessages([
                'parent_id' => 'A category cannot be filed under itself.',
            ]);
        }

        // Filing under a sub-category would make a third level.
        if (Category::whereKey($parentId)->whereNotNull('parent_id')->exists()) {
            throw ValidationException::withMessages([
                'parent_id' => 'Pick a top-level category — categories only go two levels deep.',
            ]);
        }

        // And a category that is already a parent cannot become a child.
        if ($category && $category->children()->exists()) {
            throw ValidationException::withMessages([
                'parent_id' => 'This category has sub-categories of its own, so it cannot be filed under another.',
            ]);
        }
    }

    protected function payload(Category $c): array
    {
        return [
            'id' => $c->id,
            'name' => $c->name,
            'parent_id' => $c->parent_id,
            'parent' => $c->parent?->name,
            'sort_order' => $c->sort_order,
            'is_active' => $c->is_active,
            'menu_items_count' => $c->menu_items_count ?? 0,
            'inventory_items_count' => $c->inventory_items_count ?? 0,
            'children_count' => $c->children_count ?? 0,
            'combos_count' => $c->combos_count ?? 0,
            // Everything filed here, of every kind. Non-zero means the delete
            // will be refused, so the screen can say so before it is tried.
            'contents_count' => ($c->menu_items_count ?? 0)
                + ($c->inventory_items_count ?? 0)
                + ($c->children_count ?? 0)
                + ($c->combos_count ?? 0),
        ];
    }
}