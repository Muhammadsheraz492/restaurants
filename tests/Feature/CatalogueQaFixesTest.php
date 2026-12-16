<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\InventoryItem;
use App\Models\MenuItemVariant;
use App\Models\Tax;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * CAT-003 to CAT-012 as QA found them.
 */
class CatalogueQaFixesTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Catalogue Restaurant',
            'slug' => 'catalogue-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@catalogue.test',
            'admin_password' => 'password',
        ]);
        app(TenantContext::class)->set($this->tenant->id);
        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
    }

    protected function send(string $uri, array $data)
    {
        return $this->actingAs($this->user, 'user')->postJson("/api/v1/{$uri}", $data);
    }

    protected function menuItem(array $data)
    {
        return $this->send('catalogue/menu-items', $data + ['name' => 'QA-Item '.uniqid()]);
    }

    protected function group(string $name, array $modifiers, string $type = 'multiple')
    {
        return $this->send('catalogue/modifier-groups', [
            'name' => $name, 'selection_type' => $type, 'modifiers' => $modifiers,
        ]);
    }

    /* ---- CAT-003 --------------------------------------------------------- */

    public function test_catalogue_and_pricing_names_are_unique(): void
    {
        $this->send('catalogue/taxes', ['name' => 'QA-GST 16%', 'rate' => 16])->assertCreated();
        $this->send('catalogue/taxes', ['name' => 'qa-gst 16%', 'rate' => 16])
            ->assertStatus(422)->assertJsonValidationErrors('name');

        $this->send('catalogue/categories', ['name' => 'QA-Burgers'])->assertCreated();
        $this->send('catalogue/categories', ['name' => 'QA-Burgers'])
            ->assertStatus(422)->assertJsonValidationErrors('name');

        $this->group('QA-Extras', [['name' => 'Cheese']])->assertCreated();
        $this->group('QA-Extras', [['name' => 'Cheese']])->assertStatus(422)->assertJsonValidationErrors('name');

        $variant = MenuItemVariant::where('menu_item_id', $this->menuItem(['variants' => [['name' => 'Regular', 'price' => 50000]]])->json('data.id'))->firstOrFail();
        $combo = fn () => $this->send('pricing/combos', [
            'name' => 'QA-Zinger Meal', 'price' => 50000, 'is_active' => true,
            'slots' => [['name' => 'Main', 'min_choices' => 1, 'max_choices' => 1, 'quantity' => 1,
                'options' => [['menu_item_variant_id' => $variant->id, 'price_delta' => 0]]]],
        ]);
        $combo()->assertCreated();
        $combo()->assertStatus(422)->assertJsonValidationErrors('name');

        $rule = fn () => $this->send('pricing/price-rules', [
            'name' => 'QA-Rule Drinks 10%', 'scope' => 'order', 'discount_type' => 'percent',
            'discount_value' => 10, 'is_active' => true,
        ]);
        $rule()->assertCreated();
        $rule()->assertStatus(422)->assertJsonValidationErrors('name');

        // Saving a record under its own name is not a clash.
        $tax = Tax::where('name', 'QA-GST 16%')->firstOrFail();
        $this->actingAs($this->user, 'user')->putJson("/api/v1/catalogue/taxes/{$tax->id}", ['name' => 'QA-GST 16%', 'rate' => 17])->assertOk();
    }

    public function test_saving_unchanged_with_an_older_photo_path_is_accepted(): void
    {
        $itemId = $this->menuItem(['name' => 'QA-Photo Burger', 'variants' => [['name' => 'Regular', 'price' => 50000]]])->json('data.id');
        $variant = MenuItemVariant::where('menu_item_id', $itemId)->firstOrFail();
        $comboId = $this->send('pricing/combos', [
            'name' => 'QA-Photo Meal', 'price' => 50000, 'is_active' => true,
            'slots' => [['name' => 'Main', 'min_choices' => 1, 'max_choices' => 1, 'quantity' => 1,
                'options' => [['menu_item_variant_id' => $variant->id, 'price_delta' => 0]]]],
        ])->assertCreated()->json('data.id');

        // A path the upload endpoint would not issue today (hyphens).
        \DB::table('combos')->where('id', $comboId)->update(['image' => 'combos/demo-old-photo.jpg']);
        \DB::table('menu_items')->where('id', $itemId)->update(['image' => 'menu/demo-old-photo.jpg']);

        $put = fn (string $uri, array $data) => $this->actingAs($this->user, 'user')->putJson("/api/v1/{$uri}", $data);

        // Re-sent as it is: no change, no error, photo kept.
        $put("pricing/combos/{$comboId}", [
            'name' => 'QA-Photo Meal', 'price' => 50000, 'image' => 'combos/demo-old-photo.jpg',
        ])->assertOk();
        $this->assertSame('combos/demo-old-photo.jpg', \DB::table('combos')->where('id', $comboId)->value('image'));
        $put("catalogue/menu-items/{$itemId}", ['name' => 'QA-Photo Burger', 'image' => 'menu/demo-old-photo.jpg'])->assertOk();
        $this->assertSame('menu/demo-old-photo.jpg', \DB::table('menu_items')->where('id', $itemId)->value('image'));

        // A different arbitrary path is still refused.
        $put("pricing/combos/{$comboId}", ['name' => 'QA-Photo Meal', 'price' => 50000, 'image' => '../../etc/passwd'])
            ->assertStatus(422)->assertJsonValidationErrors('image');
    }

    /* ---- CAT-004 --------------------------------------------------------- */

    public function test_a_dimension_has_one_base_unit(): void
    {
        $this->send('catalogue/units', ['name' => 'QA-Pound', 'code' => 'qalb', 'is_base' => true, 'dimension' => 'weight'])
            ->assertStatus(422)->assertJsonValidationErrors('is_base');

        // Built on Gram it is fine.
        $gram = Unit::where('code', 'g')->firstOrFail();
        $this->send('catalogue/units', ['name' => 'QA-Pound', 'code' => 'qalb', 'is_base' => false, 'base_unit_id' => $gram->id, 'conversion_factor' => 453.6])
            ->assertCreated();
    }

    /* ---- CAT-005 --------------------------------------------------------- */

    public function test_negative_opening_stock_is_refused_with_a_plain_message(): void
    {
        $piece = Unit::where('code', 'pc')->firstOrFail();

        $this->send('catalogue/inventory-items', [
            'name' => 'QA-NegStock2', 'sku' => 'QA-NEGSTK2', 'base_unit_id' => $piece->id,
            'opening_stock' => -10, 'opening_unit_cost' => 500,
        ])->assertStatus(422)->assertJsonValidationErrors(['opening_stock' => 'Opening stock must be 0 or more.']);

        $this->assertFalse(InventoryItem::where('name', 'QA-NegStock2')->exists());
    }

    /* ---- CAT-013 --------------------------------------------------------- */

    public function test_a_deleted_menu_items_recipes_no_longer_hold_their_ingredients(): void
    {
        $piece = Unit::where('code', 'pc')->firstOrFail();
        $ingredient = fn (string $name) => $this->send('catalogue/inventory-items', [
            'name' => $name, 'sku' => strtoupper($name), 'base_unit_id' => $piece->id,
        ])->assertCreated()->json('data.id');
        $withRecipe = function (int $variantId, int $ingredientId) use ($piece) {
            $recipe = \App\Models\Recipe::create([
                'tenant_id' => $this->tenant->id, 'recipeable_type' => MenuItemVariant::class, 'recipeable_id' => $variantId,
            ]);
            \App\Models\RecipeLine::create([
                'tenant_id' => $this->tenant->id, 'recipe_id' => $recipe->id, 'inventory_item_id' => $ingredientId,
                'unit_id' => $piece->id, 'quantity' => 1, 'quantity_base' => 1,
            ]);
        };

        // Run 2: QA2-RecIng is only in QA2-RecItem's recipe; the item is deleted.
        $recIng = $ingredient('QA2-RecIng');
        $item = $this->menuItem(['name' => 'QA2-RecItem', 'variants' => [['name' => 'Regular', 'price' => 10000]]])->json('data');
        $withRecipe($item['variants'][0]['id'], $recIng);
        $this->actingAs($this->user, 'user')->deleteJson("/api/v1/catalogue/menu-items/{$item['id']}")->assertOk();
        $this->actingAs($this->user, 'user')->deleteJson("/api/v1/catalogue/inventory-items/{$recIng}")->assertOk();

        // The same when one variant is dropped while editing the item.
        $sauce = $ingredient('QA2-Sauce');
        $item = $this->menuItem(['name' => 'QA2-TwoSizes', 'variants' => [
            ['name' => 'Small', 'price' => 10000, 'is_default' => true], ['name' => 'Large', 'price' => 15000],
        ]])->json('data');
        [$small, $large] = $item['variants'];
        $withRecipe($large['id'], $sauce);
        $this->actingAs($this->user, 'user')->putJson("/api/v1/catalogue/menu-items/{$item['id']}", [
            'variants' => [['id' => $small['id'], 'name' => 'Small', 'price' => 10000, 'is_default' => true]],
        ])->assertOk();
        $this->actingAs($this->user, 'user')->deleteJson("/api/v1/catalogue/inventory-items/{$sauce}")->assertOk();
    }

    /* ---- CAT-006 --------------------------------------------------------- */

    public function test_menu_item_variants_have_unique_names_and_one_default(): void
    {
        // Two variants with one name.
        $this->menuItem(['variants' => [['name' => 'Big', 'price' => 100, 'is_default' => true], ['name' => 'big', 'price' => 200]]])
            ->assertStatus(422)->assertJsonValidationErrors('variants.1.name');
        // Two defaults.
        $this->menuItem(['variants' => [['name' => 'S', 'price' => 100, 'is_default' => true], ['name' => 'L', 'price' => 200, 'is_default' => true]]])
            ->assertStatus(422)->assertJsonValidationErrors('variants');

        $this->menuItem(['variants' => [['name' => 'S', 'price' => 100, 'is_default' => true], ['name' => 'L', 'price' => 200]]])->assertCreated();
    }

    /* ---- CAT-007 --------------------------------------------------------- */

    public function test_modifier_group_options_are_checked(): void
    {
        $this->group('QA-Spice', [['name' => 'Mild', 'is_default' => true], ['name' => 'Hot', 'is_default' => true]], 'single')
            ->assertStatus(422)->assertJsonValidationErrors('modifiers');
        $this->group('QA-Dup', [['name' => 'X', 'price_delta' => 0], ['name' => 'X', 'price_delta' => 100]])
            ->assertStatus(422)->assertJsonValidationErrors('modifiers.1.name');

        // Several defaults are fine where several can be picked.
        $this->group('QA-Toppings', [['name' => 'Cheese', 'is_default' => true], ['name' => 'Olives', 'is_default' => true]])->assertCreated();
    }

    /* ---- CAT-008 --------------------------------------------------------- */

    public function test_modifier_picks_cannot_exceed_the_options(): void
    {
        $groupId = $this->group('QA-Extras', [['name' => 'Cheese'], ['name' => 'Jalapeno']])->json('data.id');
        $item = fn (int $min, ?int $max) => $this->menuItem([
            'variants' => [['name' => 'Regular', 'price' => 50000]],
            'modifier_groups' => [['modifier_group_id' => $groupId, 'min_selections' => $min, 'max_selections' => $max]],
        ]);

        $item(3, 5)->assertStatus(422)->assertJsonValidationErrors(['modifier_groups.0.min_selections', 'modifier_groups.0.max_selections']);
        $item(1, 2)->assertCreated();
    }

    /* ---- CAT-009 --------------------------------------------------------- */

    public function test_a_menu_price_has_a_ceiling(): void
    {
        // A price nobody means (Rs 99,999,999,999.99).
        $this->menuItem(['variants' => [['name' => 'Regular', 'price' => 9999999999999]]])
            ->assertStatus(422)->assertJsonValidationErrors('variants.0.price');

        $this->menuItem(['variants' => [['name' => 'Regular', 'price' => 10000000]]])->assertCreated();
    }

    /* ---- CAT-010 --------------------------------------------------------- */

    public function test_a_bad_price_is_said_in_plain_words(): void
    {
        $this->menuItem(['variants' => [['name' => 'Regular', 'price' => -5000]]])
            ->assertStatus(422)->assertJsonValidationErrors(['variants.0.price' => 'The price must be 0 or more.']);
    }

    public function test_no_message_names_an_internal_field_path(): void
    {
        $noPath = function ($response) {
            $response->assertStatus(422);
            foreach ($response->json('errors') as $field => $messages) {
                foreach ($messages as $message) {
                    $this->assertDoesNotMatchRegularExpression('/[a-z_]+\.\d+/', $message, "{$field}: {$message}");
                }
            }
            $this->assertDoesNotMatchRegularExpression('/[a-z_]+\.\d+/', (string) $response->json('message'));
        };

        // Run 2: two variants with one SKU, and an over-long variant name.
        $noPath($this->menuItem(['variants' => [
            ['name' => 'Small', 'price' => 100, 'sku' => 'QA2-VS-1'],
            ['name' => 'Big', 'price' => 200, 'sku' => 'QA2-VS-1'],
        ]]));
        $noPath($this->menuItem(['variants' => [['name' => str_repeat('n', 300), 'price' => 100]]]));

        // The API-only ones seen in the same run: an option price that is not a number.
        $noPath($this->group('QA-Paths', [['name' => 'X', 'price_delta' => 'abc']]));

        // Run 3: combo slot options and price-rule conditions (API only).
        $noPath($this->actingAs($this->user, 'user')->postJson('/api/v1/pricing/combos', [
            'name' => 'QA3-Paths',
            'price' => 50000,
            'slots' => [['name' => 'Drink', 'options' => [['menu_item_variant_id' => 999999, 'price_delta' => 'abc']]]],
        ]));
        $noPath($this->actingAs($this->user, 'user')->postJson('/api/v1/pricing/price-rules', [
            'name' => 'QA3-Paths',
            'scope' => 'item',
            'discount_type' => 'percent',
            'discount_value' => 10,
            'conditions' => [['type' => 'weird']],
        ]));
    }

    /* ---- CAT-014 --------------------------------------------------------- */

    public function test_an_out_of_range_sort_order_is_refused_not_a_server_error(): void
    {
        $regular = fn (array $extra = []) => [['name' => 'Regular', 'price' => 50000] + $extra];

        // Run 3: all three were HTTP 500 and nothing saved.
        $this->menuItem(['variants' => $regular(['sort_order' => -1])])
            ->assertStatus(422)->assertJsonValidationErrors('variants.0.sort_order');
        $this->menuItem(['variants' => $regular(['sort_order' => 99999999999])])
            ->assertStatus(422)->assertJsonValidationErrors('variants.0.sort_order');
        $this->menuItem(['sort_order' => 99999999999, 'variants' => $regular()])
            ->assertStatus(422)->assertJsonValidationErrors('sort_order');

        // Already right, and must stay so.
        $this->menuItem(['sort_order' => -1, 'variants' => $regular()])->assertStatus(422);
        $this->menuItem(['variants' => $regular(['sort_order' => 'abc'])])->assertStatus(422);
        $this->menuItem(['sort_order' => 5, 'variants' => $regular(['sort_order' => 0])])->assertCreated();
    }

    /* ---- CAT-012 --------------------------------------------------------- */

    public function test_the_till_only_gets_categories_with_something_to_sell(): void
    {
        $drinks = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'QA-Cold Drinks', 'is_active' => true]);
        $ingredients = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'QA-Ingredients', 'is_active' => true]);
        $burgers = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'QA-Burgers', 'is_active' => true]);
        $this->menuItem(['category_id' => $burgers->id, 'variants' => [['name' => 'Regular', 'price' => 50000]]])->assertCreated();

        $names = collect($this->actingAs($this->user, 'user')->getJson('/api/v1/menu')->assertOk()->json('categories'))->pluck('name');

        $this->assertContains('QA-Burgers', $names);
        $this->assertNotContains($drinks->name, $names);
        $this->assertNotContains($ingredients->name, $names);
    }
}
