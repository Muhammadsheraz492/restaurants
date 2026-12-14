<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\MenuItem;
use App\Models\MenuItemVariant;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The menu-item list and its SKU.
 *
 * ACTIVE and AVAILABLE answer different questions — whether the item is on the
 * menu at all, and whether it can be sold right now — so the list and its
 * counts keep them apart.
 */
class MenuItemCatalogueTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Menu Test Restaurant',
            'slug' => 'menu-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@menu.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);

        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
    }

    protected function category(string $name = 'Mains'): Category
    {
        return Category::firstOrCreate(['name' => $name], ['sort_order' => 0, 'is_active' => true]);
    }

    protected function create(array $payload = [])
    {
        return $this->actingAs($this->user, 'user')->postJson('/api/v1/catalogue/menu-items', array_merge([
            'name' => 'Margherita Pizza',
            'variants' => [['name' => 'Regular', 'price' => 90000, 'is_default' => true]],
        ], $payload));
    }

    protected function index(string $query = ''): array
    {
        return $this->actingAs($this->user, 'user')
            ->getJson('/api/v1/catalogue/menu-items'.($query ? "?{$query}" : ''))
            ->assertOk()
            ->json();
    }

    public function test_a_sku_is_generated_from_the_name_when_none_is_given(): void
    {
        $this->create()->assertStatus(201);

        $this->assertSame('MARGHERITA-PIZZA', MenuItem::firstOrFail()->sku);
    }

    public function test_a_generated_sku_never_collides(): void
    {
        $this->create()->assertStatus(201);
        $this->create()->assertStatus(201);

        $this->assertSame(
            ['MARGHERITA-PIZZA', 'MARGHERITA-PIZZA-2'],
            MenuItem::orderBy('id')->pluck('sku')->all(),
        );
    }

    public function test_a_typed_sku_is_kept(): void
    {
        $this->create(['sku' => 'PIZ-01'])->assertStatus(201);

        $this->assertSame('PIZ-01', MenuItem::firstOrFail()->sku);
    }

    public function test_the_list_counts_active_sold_out_and_unpriced_items(): void
    {
        $this->create(['name' => 'On sale'])->assertStatus(201);
        // Active but 86'd — on the menu, off the till.
        $this->create(['name' => 'Sold out', 'is_available' => false])->assertStatus(201);
        $this->create(['name' => 'Retired', 'is_active' => false])->assertStatus(201);
        // A variant priced at zero is given away at every sale.
        $this->create([
            'name' => 'Free lunch',
            'variants' => [['name' => 'Regular', 'price' => 0, 'is_default' => true]],
        ])->assertStatus(201);

        $kpis = $this->index()['meta']['kpis'];

        $this->assertSame(4, $kpis['total']);
        $this->assertSame(3, $kpis['active']);
        $this->assertSame(1, $kpis['unavailable']);
        $this->assertSame(1, $kpis['unpriced']);
    }

    public function test_the_list_can_be_filtered(): void
    {
        $mains = $this->category('Mains');
        $drinks = $this->category('Drinks');

        $this->create(['name' => 'Pizza', 'category_id' => $mains->id])->assertStatus(201);
        $this->create(['name' => 'Cola', 'category_id' => $drinks->id, 'is_available' => false])->assertStatus(201);
        $this->create(['name' => 'Retired', 'is_active' => false])->assertStatus(201);

        $this->assertSame(['Pizza'], collect($this->index("category_id={$mains->id}")['data'])->pluck('name')->all());
        $this->assertSame(['Cola'], collect($this->index('is_available=0')['data'])->pluck('name')->all());
        $this->assertSame(['Retired'], collect($this->index('is_active=0')['data'])->pluck('name')->all());
        // Searching finds the SKU as well as the name.
        $this->assertSame(['Cola'], collect($this->index('search=COLA')['data'])->pluck('name')->all());
    }

    public function test_the_filters_do_not_move_the_headline_counts(): void
    {
        $this->create(['name' => 'On sale'])->assertStatus(201);
        $this->create(['name' => 'Retired', 'is_active' => false])->assertStatus(201);

        $body = $this->index('is_active=0');

        $this->assertCount(1, $body['data']);
        $this->assertSame(2, $body['meta']['kpis']['total']);
        $this->assertSame(1, $body['meta']['kpis']['active']);
    }

    public function test_a_row_carries_its_sku_and_both_flags(): void
    {
        $this->create(['name' => 'Sold out', 'is_available' => false])->assertStatus(201);

        $row = $this->index()['data'][0];

        $this->assertSame('SOLD-OUT', $row['sku']);
        $this->assertTrue($row['is_active']);
        $this->assertFalse($row['is_available']);
    }

    /* ---- Variant SKUs ---------------------------------------------------- */

    public function test_each_variant_gets_its_own_code_from_the_items(): void
    {
        // What is scanned and rung up is a VARIANT, not the product.
        $this->create([
            'name' => 'Margherita Pizza',
            'variants' => [
                ['name' => 'Regular', 'price' => 90000, 'is_default' => true],
                ['name' => 'Large', 'price' => 130000],
            ],
        ])->assertStatus(201);

        $item = MenuItem::firstOrFail();

        $this->assertSame('MARGHERITA-PIZZA', $item->sku);
        $this->assertSame(
            ['MARGHERITA-PIZZA-REGULAR', 'MARGHERITA-PIZZA-LARGE'],
            $item->variants()->orderBy('sort_order')->pluck('sku')->all(),
        );
    }

    public function test_a_typed_variant_code_is_kept(): void
    {
        $this->create([
            'variants' => [['name' => 'Regular', 'price' => 90000, 'is_default' => true, 'sku' => 'PIZ-REG']],
        ])->assertStatus(201);

        $this->assertSame('PIZ-REG', MenuItemVariant::firstOrFail()->sku);
    }

    public function test_variant_codes_never_collide(): void
    {
        // Two products of the same name would otherwise produce the same code.
        $this->create()->assertStatus(201);
        $this->create()->assertStatus(201);

        $skus = MenuItemVariant::orderBy('id')->pluck('sku')->all();

        $this->assertSame($skus, array_unique($skus));
    }

    public function test_the_list_carries_each_items_variants_for_pickers(): void
    {
        // The aggregator SKU mapping picks a variant straight off this list.
        $this->create([
            'name' => 'Beef Burger',
            'variants' => [
                ['name' => 'Regular', 'price' => 65000, 'is_default' => true],
                ['name' => 'Large', 'price' => 80000],
            ],
        ])->assertStatus(201);

        $row = $this->index()['data'][0];

        $this->assertSame(['Regular', 'Large'], array_column($row['variants'], 'name'));
        $this->assertSame(MenuItemVariant::orderBy('id')->pluck('id')->all(), array_column($row['variants'], 'id'));
    }

    public function test_a_typed_sku_already_used_by_another_item_is_refused(): void
    {
        $this->create(['name' => 'Beef Burger', 'sku' => 'QA-BEEF'])->assertStatus(201);

        $this->create(['name' => 'Dup Burger', 'sku' => 'QA-BEEF'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('sku');

        $this->assertSame(1, MenuItem::where('sku', 'QA-BEEF')->count());
    }

    public function test_a_variant_sku_used_by_another_item_or_its_variant_is_refused(): void
    {
        $this->create([
            'name' => 'Beef Burger',
            'sku' => 'QA-BEEF',
            'variants' => [['name' => 'Regular', 'price' => 65000, 'is_default' => true, 'sku' => 'QA-BEEF-R']],
        ])->assertStatus(201);

        foreach (['QA-BEEF', 'QA-BEEF-R'] as $taken) {
            $this->create([
                'name' => 'Other',
                'variants' => [['name' => 'Regular', 'price' => 100, 'is_default' => true, 'sku' => $taken]],
            ])->assertStatus(422)->assertJsonValidationErrors('variants.0.sku');
        }
    }

    public function test_two_variants_of_one_item_cannot_share_a_sku(): void
    {
        $this->create([
            'variants' => [
                ['name' => 'Small', 'price' => 50000, 'is_default' => true, 'sku' => 'PIZ'],
                ['name' => 'Large', 'price' => 90000, 'sku' => 'piz'],
            ],
        ])->assertStatus(422);
    }

    public function test_saving_an_item_again_keeps_its_own_skus(): void
    {
        // A lone variant carries its item's own code; re-saving must not
        // count the item as colliding with itself.
        $id = $this->create(['name' => 'Beef Burger', 'sku' => 'QA-BEEF'])->assertStatus(201)->json('data.id');
        $variant = MenuItemVariant::where('menu_item_id', $id)->sole();

        $this->actingAs($this->user, 'user')->putJson("/api/v1/catalogue/menu-items/{$id}", [
            'name' => 'Beef Burger',
            'sku' => 'QA-BEEF',
            'variants' => [['id' => $variant->id, 'name' => 'Regular', 'price' => 90000, 'is_default' => true, 'sku' => $variant->sku]],
        ])->assertOk();
    }

    /* ---- Duplicate ------------------------------------------------------- */

    public function test_duplicating_copies_variants_and_arrives_inactive(): void
    {
        $this->create([
            'name' => 'Margherita Pizza',
            'variants' => [
                ['name' => 'Regular', 'price' => 90000, 'is_default' => true],
                ['name' => 'Large', 'price' => 130000],
            ],
        ])->assertStatus(201);

        $original = MenuItem::firstOrFail();

        $copy = $this->actingAs($this->user, 'user')
            ->postJson("/api/v1/catalogue/menu-items/{$original->id}/duplicate")
            ->assertStatus(201)
            ->json('data');

        $this->assertSame('Margherita Pizza (copy)', $copy['name']);
        // A half-edited copy must never reach the till.
        $this->assertFalse($copy['is_active']);
        $this->assertCount(2, $copy['variants']);
        $this->assertSame([90000, 130000], array_column($copy['variants'], 'price'));

        // Fresh codes on both the item and every variant.
        $this->assertNotSame($original->sku, $copy['sku']);
        $originalSkus = $original->variants()->pluck('sku')->all();
        foreach ($copy['variants'] as $variant) {
            $this->assertNotContains($variant['sku'], $originalSkus);
        }
    }

    public function test_duplicating_twice_keeps_naming_them_apart(): void
    {
        $this->create(['name' => 'Pizza'])->assertStatus(201);
        $id = MenuItem::firstOrFail()->id;

        $this->actingAs($this->user, 'user')->postJson("/api/v1/catalogue/menu-items/{$id}/duplicate")->assertStatus(201);
        $this->actingAs($this->user, 'user')->postJson("/api/v1/catalogue/menu-items/{$id}/duplicate")->assertStatus(201);

        $this->assertSame(
            ['Pizza', 'Pizza (copy)', 'Pizza (copy 2)'],
            MenuItem::orderBy('id')->pluck('name')->all(),
        );
    }

    /* --- Modifier group rules ------------------------------------------- */

    protected function group(): \App\Models\ModifierGroup
    {
        $group = \App\Models\ModifierGroup::create([
            'name' => 'Toppings',
            'selection_type' => 'multiple',
            'applies_to_all' => false,
            'is_active' => true,
        ]);
        // Enough options for every pick count used below: picks may never
        // be more than the group offers (CAT-008).
        foreach (['Cheese', 'Olives', 'Onion', 'Jalapeno', 'Mushroom'] as $i => $name) {
            $group->modifiers()->create(['name' => $name, 'price_delta' => 0, 'is_active' => true, 'sort_order' => $i]);
        }

        return $group;
    }

    public function test_a_group_min_above_its_max_is_refused(): void
    {
        $this->create([
            'modifier_groups' => [[
                'modifier_group_id' => $this->group()->id,
                'min_selections' => 3,
                'max_selections' => 2,
            ]],
        ])->assertStatus(422)->assertJsonValidationErrors('modifier_groups.0.max_selections');
    }

    public function test_a_group_min_at_or_below_its_max_is_accepted(): void
    {
        $gid = $this->group()->id;

        $this->create([
            'modifier_groups' => [['modifier_group_id' => $gid, 'min_selections' => 2, 'max_selections' => 2]],
        ])->assertStatus(201);

        // No ceiling at all is always fine, whatever the floor.
        $this->create([
            'name' => 'Pepperoni Pizza',
            'modifier_groups' => [['modifier_group_id' => $gid, 'min_selections' => 5, 'max_selections' => null]],
        ])->assertStatus(201);
    }
}
