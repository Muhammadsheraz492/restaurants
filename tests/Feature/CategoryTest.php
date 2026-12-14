<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\InventoryItem;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Categories.
 *
 * Two rules hold the tree together: a category is only deleted once it is
 * EMPTY, and the tree is only ever TWO levels deep — a group, and the things
 * in it.
 */
class CategoryTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Category Test Restaurant',
            'slug' => 'category-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@category.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);

        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
    }

    protected function category(string $name, ?int $parentId = null): Category
    {
        return Category::create(['name' => $name, 'parent_id' => $parentId, 'sort_order' => 0, 'is_active' => true]);
    }

    /* ---- Deleting only what is empty ------------------------------------ */

    public function test_an_empty_category_is_deleted(): void
    {
        $category = $this->category('Sundries');

        $this->actingAs($this->user, 'user')
            ->deleteJson("/api/v1/catalogue/categories/{$category->id}")
            ->assertOk();

        $this->assertNull(Category::find($category->id));
    }

    public function test_a_category_with_sub_categories_cannot_be_deleted(): void
    {
        // parent_id is nullOnDelete, so this used to succeed silently and
        // promote every child to the top level without a word.
        $parent = $this->category('Drinks');
        $this->category('Hot drinks', $parent->id);

        $this->actingAs($this->user, 'user')
            ->deleteJson("/api/v1/catalogue/categories/{$parent->id}")
            ->assertStatus(422)
            ->assertJsonPath('errors.category.0', 'Move or delete its 1 sub-category first.');

        $this->assertNotNull(Category::find($parent->id));
    }

    public function test_a_category_holding_items_cannot_be_deleted(): void
    {
        $category = $this->category('Dry goods');
        $unit = Unit::where('code', 'kg')->firstOrFail();

        InventoryItem::create([
            'name' => 'Flour',
            'category_id' => $category->id,
            'base_unit_id' => $unit->id,
            'cost_per_base_unit' => 10000,
            'on_hand_base' => 0,
            'is_active' => true,
        ]);

        $this->actingAs($this->user, 'user')
            ->deleteJson("/api/v1/catalogue/categories/{$category->id}")
            ->assertStatus(422)
            ->assertJsonPath('errors.category.0', 'Move or delete its 1 inventory item first.');

        // The item keeps its category rather than being quietly orphaned.
        $this->assertSame($category->id, InventoryItem::firstOrFail()->category_id);
    }

    public function test_everything_still_filed_is_named_in_one_sentence(): void
    {
        $category = $this->category('Bakery');
        $this->category('Breads', $category->id);
        $this->category('Pastries', $category->id);
        $unit = Unit::where('code', 'kg')->firstOrFail();

        InventoryItem::create([
            'name' => 'Yeast',
            'category_id' => $category->id,
            'base_unit_id' => $unit->id,
            'cost_per_base_unit' => 100,
            'on_hand_base' => 0,
            'is_active' => true,
        ]);

        $this->actingAs($this->user, 'user')
            ->deleteJson("/api/v1/catalogue/categories/{$category->id}")
            ->assertStatus(422)
            ->assertJsonPath('errors.category.0', 'Move or delete its 2 sub-categories and 1 inventory item first.');
    }

    public function test_the_list_says_what_a_category_holds_before_the_delete_is_tried(): void
    {
        $parent = $this->category('Drinks');
        $this->category('Hot drinks', $parent->id);

        $rows = collect($this->actingAs($this->user, 'user')
            ->getJson('/api/v1/catalogue/categories')
            ->assertOk()
            ->json('data'));

        $this->assertSame(1, $rows->firstWhere('name', 'Drinks')['contents_count']);
        $this->assertSame(0, $rows->firstWhere('name', 'Hot drinks')['contents_count']);
    }

    /* ---- Two levels, no deeper ------------------------------------------ */

    public function test_a_category_can_be_filed_under_a_top_level_one(): void
    {
        $parent = $this->category('Drinks');

        $this->actingAs($this->user, 'user')->postJson('/api/v1/catalogue/categories', [
            'name' => 'Hot drinks',
            'parent_id' => $parent->id,
        ])->assertStatus(201);

        $this->assertSame($parent->id, Category::where('name', 'Hot drinks')->firstOrFail()->parent_id);
    }

    public function test_a_sub_category_cannot_itself_be_a_parent(): void
    {
        $parent = $this->category('Drinks');
        $child = $this->category('Hot drinks', $parent->id);

        // A third level would have to be drawn somewhere, and every screen
        // listing categories would have to decide how far down to walk.
        $this->actingAs($this->user, 'user')->postJson('/api/v1/catalogue/categories', [
            'name' => 'Espresso',
            'parent_id' => $child->id,
        ])->assertStatus(422)
            ->assertJsonPath('errors.parent_id.0', 'Pick a top-level category — categories only go two levels deep.');

        $this->assertSame(0, Category::where('name', 'Espresso')->count());
    }

    public function test_a_category_with_children_cannot_be_given_a_parent(): void
    {
        $other = $this->category('Menu');
        $parent = $this->category('Drinks');
        $this->category('Hot drinks', $parent->id);

        $this->actingAs($this->user, 'user')
            ->putJson("/api/v1/catalogue/categories/{$parent->id}", ['parent_id' => $other->id])
            ->assertStatus(422)
            ->assertJsonPath('errors.parent_id.0', 'This category has sub-categories of its own, so it cannot be filed under another.');

        $this->assertNull(Category::find($parent->id)->parent_id);
    }

    public function test_a_category_cannot_be_filed_under_itself(): void
    {
        $category = $this->category('Drinks');

        $this->actingAs($this->user, 'user')
            ->putJson("/api/v1/catalogue/categories/{$category->id}", ['parent_id' => $category->id])
            ->assertStatus(422)
            ->assertJsonPath('errors.parent_id.0', 'A category cannot be filed under itself.');
    }
}
