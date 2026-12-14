<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\InventoryItem;
use App\Models\MenuItem;
use App\Models\MenuItemVariant;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The recipe screen.
 *
 * A recipe belongs to a VARIANT, not to the item — a Large and a Regular are
 * not made of the same amount of anything — so the list is every variant the
 * kitchen sells, and the ones with no recipe are counted rather than hidden:
 * an uncosted variant's margin is a guess.
 */
class RecipeTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Recipe Test Restaurant',
            'slug' => 'recipe-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@recipe.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);

        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
    }

    protected function unit(string $code): Unit
    {
        return Unit::where('code', $code)->firstOrFail();
    }

    /** A pizza at Rs 900 with a Large at Rs 1,200. */
    protected function pizza(): MenuItem
    {
        $category = Category::firstOrCreate(['name' => 'Mains'], ['sort_order' => 0, 'is_active' => true]);

        $item = MenuItem::create([
            'tenant_id' => $this->tenant->id,
            'category_id' => $category->id,
            'name' => 'Margherita Pizza',
            'sku' => 'MARGHERITA-PIZZA',
            'is_active' => true,
            'is_available' => true,
        ]);

        MenuItemVariant::create([
            'tenant_id' => $this->tenant->id,
            'menu_item_id' => $item->id,
            'name' => 'Regular',
            'price' => 90000,
            'is_default' => true,
            'sort_order' => 0,
        ]);
        MenuItemVariant::create([
            'tenant_id' => $this->tenant->id,
            'menu_item_id' => $item->id,
            'name' => 'Large',
            'price' => 120000,
            'is_default' => false,
            'sort_order' => 1,
        ]);

        return $item->fresh('variants');
    }

    /** Flour at Rs 1 per gram, so the arithmetic in these tests is readable. */
    protected function flour(): InventoryItem
    {
        return InventoryItem::create([
            'tenant_id' => $this->tenant->id,
            'base_unit_id' => $this->unit('g')->id,
            'name' => 'Flour',
            'sku' => 'FLOUR',
            'cost_per_base_unit' => 100,
            'is_active' => true,
        ]);
    }

    protected function index(string $query = ''): array
    {
        return $this->actingAs($this->user, 'user')
            ->getJson('/api/v1/catalogue/recipes'.($query ? "?{$query}" : ''))
            ->assertOk()
            ->json();
    }

    protected function saveRecipe(MenuItemVariant $variant, array $lines, ?string $notes = null)
    {
        return $this->actingAs($this->user, 'user')
            ->putJson("/api/v1/catalogue/variants/{$variant->id}/recipe", [
                'notes' => $notes,
                'lines' => $lines,
            ]);
    }

    public function test_the_list_is_every_variant_whether_or_not_it_has_a_recipe(): void
    {
        $this->pizza();

        $res = $this->index();

        $this->assertCount(2, $res['data']);
        $this->assertSame(['Regular', 'Large'], array_column($res['data'], 'variant'));
        $this->assertSame([false, false], array_column($res['data'], 'has_recipe'));
        $this->assertSame(2, $res['meta']['kpis']['total']);
        $this->assertSame(2, $res['meta']['kpis']['missing']);
        // Nothing is costed, so an average food cost would be a made-up number.
        $this->assertNull($res['meta']['kpis']['average_food_cost']);
    }

    public function test_saving_a_recipe_costs_only_that_variant(): void
    {
        $item = $this->pizza();
        $regular = $item->variants->firstWhere('name', 'Regular');

        // 200 g of flour at Rs 1/g = Rs 200 against a Rs 900 price.
        $this->saveRecipe($regular, [[
            'inventory_item_id' => $this->flour()->id,
            'unit_id' => $this->unit('g')->id,
            'quantity' => 200,
            'waste_pct' => 0,
        ]])->assertOk();

        $rows = collect($this->index()['data'])->keyBy('variant');

        $this->assertTrue($rows['Regular']['has_recipe']);
        $this->assertSame(1, $rows['Regular']['lines_count']);
        $this->assertSame(20000, $rows['Regular']['food_cost']);
        $this->assertEquals(22.22, $rows['Regular']['food_cost_percent']);
        $this->assertSame(70000, $rows['Regular']['margin']);

        // The Large is a different recipe and stays uncosted until it has one.
        $this->assertFalse($rows['Large']['has_recipe']);
        $this->assertNull($rows['Large']['food_cost_percent']);
    }

    public function test_waste_is_carried_into_the_food_cost(): void
    {
        $item = $this->pizza();
        $regular = $item->variants->firstWhere('name', 'Regular');

        // 200 g plus 10% trim = Rs 220.
        $this->saveRecipe($regular, [[
            'inventory_item_id' => $this->flour()->id,
            'unit_id' => $this->unit('g')->id,
            'quantity' => 200,
            'waste_pct' => 10,
        ]])->assertOk();

        $row = collect($this->index()['data'])->firstWhere('variant', 'Regular');

        $this->assertSame(22000, $row['food_cost']);
    }

    public function test_a_quantity_in_a_bigger_unit_is_converted_to_the_ingredients_own(): void
    {
        $item = $this->pizza();
        $regular = $item->variants->firstWhere('name', 'Regular');

        // Half a kilo of flour measured in kg, costed in grams: Rs 500.
        $this->saveRecipe($regular, [[
            'inventory_item_id' => $this->flour()->id,
            'unit_id' => $this->unit('kg')->id,
            'quantity' => 0.5,
            'waste_pct' => 0,
        ]])->assertOk();

        $row = collect($this->index()['data'])->firstWhere('variant', 'Regular');

        $this->assertSame(50000, $row['food_cost']);
    }

    public function test_an_ingredient_kept_in_a_derived_unit_still_takes_its_whole_family(): void
    {
        $item = $this->pizza();

        // Chicken kept in KG — itself a unit built on the gram — and written
        // into the recipe in grams. Both belong to the same family, so the
        // line is accepted and costed against the kilo price.
        $chicken = InventoryItem::create([
            'tenant_id' => $this->tenant->id,
            'base_unit_id' => $this->unit('kg')->id,
            'name' => 'Chicken',
            'sku' => 'CHICKEN',
            'cost_per_base_unit' => 100000,
            'is_active' => true,
        ]);

        $this->saveRecipe($item->variants->firstWhere('name', 'Regular'), [[
            'inventory_item_id' => $chicken->id,
            'unit_id' => $this->unit('g')->id,
            'quantity' => 200,
            'waste_pct' => 0,
        ]])->assertOk();

        $row = collect($this->index()['data'])->firstWhere('variant', 'Regular');

        // 200 g of a Rs 1,000/kg bird = Rs 200.
        $this->assertSame(20000, $row['food_cost']);
    }

    public function test_an_ingredient_cannot_be_measured_in_a_unit_of_another_kind(): void
    {
        $item = $this->pizza();

        // Flour is kept in grams; millilitres measure something else entirely.
        $this->saveRecipe($item->variants->firstWhere('name', 'Regular'), [[
            'inventory_item_id' => $this->flour()->id,
            'unit_id' => $this->unit('ml')->id,
            'quantity' => 200,
            'waste_pct' => 0,
        ]])->assertStatus(422)->assertJsonValidationErrors('lines.0.unit_id');

        // And the refusal left no half-written recipe behind.
        $this->assertFalse(collect($this->index()['data'])->firstWhere('variant', 'Regular')['has_recipe']);
    }

    public function test_the_list_filters_by_whether_a_recipe_exists(): void
    {
        $item = $this->pizza();
        $this->saveRecipe($item->variants->firstWhere('name', 'Regular'), [[
            'inventory_item_id' => $this->flour()->id,
            'unit_id' => $this->unit('g')->id,
            'quantity' => 200,
            'waste_pct' => 0,
        ]])->assertOk();

        $costed = $this->index('state=costed')['data'];
        $missing = $this->index('state=missing')['data'];

        $this->assertSame(['Regular'], array_column($costed, 'variant'));
        $this->assertSame(['Large'], array_column($missing, 'variant'));
    }

    public function test_the_list_finds_a_variant_by_item_variant_or_category(): void
    {
        $this->pizza();

        $this->assertCount(2, $this->index('q=margherita')['data']);
        $this->assertCount(1, $this->index('q=large')['data']);
        $this->assertCount(2, $this->index('q=mains')['data']);
        $this->assertCount(0, $this->index('q=biryani')['data']);
    }

    public function test_a_variant_over_35_percent_is_counted_as_high_cost(): void
    {
        $item = $this->pizza();

        // Rs 400 of flour in a Rs 900 pizza — 44%.
        $this->saveRecipe($item->variants->firstWhere('name', 'Regular'), [[
            'inventory_item_id' => $this->flour()->id,
            'unit_id' => $this->unit('g')->id,
            'quantity' => 400,
            'waste_pct' => 0,
        ]])->assertOk();

        $res = $this->index();

        $this->assertSame(1, $res['meta']['kpis']['high_cost']);
        $this->assertSame(['Regular'], array_column($this->index('state=high')['data'], 'variant'));
    }

    public function test_the_recipe_of_one_variant_reads_back_with_its_lines_and_notes(): void
    {
        $item = $this->pizza();
        $regular = $item->variants->firstWhere('name', 'Regular');

        $this->saveRecipe($regular, [[
            'inventory_item_id' => $this->flour()->id,
            'unit_id' => $this->unit('g')->id,
            'quantity' => 200,
            'waste_pct' => 0,
        ]], 'Rest the dough for an hour.')->assertOk();

        $recipe = $this->actingAs($this->user, 'user')
            ->getJson("/api/v1/catalogue/variants/{$regular->id}/recipe")
            ->assertOk()
            ->json('data');

        $this->assertSame('Rest the dough for an hour.', $recipe['notes']);
        $this->assertSame(90000, $recipe['price']);
        $this->assertSame(20000, $recipe['food_cost']);
        $this->assertCount(1, $recipe['lines']);
        $this->assertSame('Flour', $recipe['lines'][0]['inventory_item']);
        $this->assertSame('g', $recipe['lines'][0]['unit']);
        $this->assertSame(20000, $recipe['lines'][0]['line_cost']);
    }

    public function test_saving_an_empty_recipe_clears_the_lines(): void
    {
        $item = $this->pizza();
        $regular = $item->variants->firstWhere('name', 'Regular');

        $this->saveRecipe($regular, [[
            'inventory_item_id' => $this->flour()->id,
            'unit_id' => $this->unit('g')->id,
            'quantity' => 200,
            'waste_pct' => 0,
        ]])->assertOk();

        $this->saveRecipe($regular, [])->assertOk();

        $row = collect($this->index()['data'])->firstWhere('variant', 'Regular');

        $this->assertFalse($row['has_recipe']);
        $this->assertSame(0, $row['lines_count']);
    }
}
