<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\MenuItem;
use App\Models\Modifier;
use App\Models\ModifierGroup;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Modifier groups — the options a customer is offered on a menu item.
 *
 * A group attached to nothing shows up nowhere at the till, so the list has to
 * say which those are rather than leaving them to be found during service.
 */
class ModifierGroupTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Modifier Test Restaurant',
            'slug' => 'modifier-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@modifier.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);

        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
    }

    protected function group(string $name, array $attrs = [], array $options = []): ModifierGroup
    {
        $group = ModifierGroup::create(array_merge([
            'name' => $name,
            'selection_type' => 'single',
            'applies_to_all' => false,
            'is_active' => true,
        ], $attrs));

        foreach ($options as $i => [$optionName, $price, $active]) {
            Modifier::create([
                'modifier_group_id' => $group->id,
                'name' => $optionName,
                'price_delta' => $price,
                'is_default' => false,
                'is_active' => $active,
                'sort_order' => $i,
            ]);
        }

        return $group;
    }

    protected function menuItem(string $name): MenuItem
    {
        $category = Category::firstOrCreate(['name' => 'Mains'], ['sort_order' => 0, 'is_active' => true]);

        return MenuItem::create([
            'category_id' => $category->id,
            'name' => $name,
            'is_active' => true,
        ]);
    }

    /** The pivot carries tenant_id, exactly as the controller writes it. */
    protected function attach(ModifierGroup $group, string $itemName): void
    {
        $group->menuItems()->syncWithPivotValues(
            [$this->menuItem($itemName)->id],
            ['tenant_id' => $group->tenant_id],
            true,
        );
    }

    protected function index(string $query = ''): array
    {
        return $this->actingAs($this->user, 'user')
            ->getJson('/api/v1/catalogue/modifier-groups'.($query ? "?{$query}" : ''))
            ->assertOk()
            ->json();
    }

    public function test_the_list_counts_groups_options_and_what_is_attached_to_nothing(): void
    {
        $this->group('Add-ons', ['applies_to_all' => true], [
            ['Extra cheese', 5000, true],
            ['Bacon', 8000, false],
        ]);
        // Built and never attached — it shows up nowhere at the till.
        $this->group('Orphan', [], [['Nothing', 0, true]]);
        $this->group('Retired', ['is_active' => false, 'applies_to_all' => true]);

        $meta = $this->index()['meta'];

        $this->assertSame(3, $meta['kpis']['total']);
        $this->assertSame(2, $meta['kpis']['active']);
        $this->assertSame(3, $meta['kpis']['options']);
        $this->assertSame(1, $meta['kpis']['unassigned']);
    }

    public function test_a_row_reports_its_option_and_product_counts(): void
    {
        $group = $this->group('Add-ons', [], [
            ['Extra cheese', 5000, true],
            ['Bacon', 8000, false],
        ]);
        $this->attach($group, 'Burger');

        $row = collect($this->index()['data'])->firstWhere('name', 'Add-ons');

        $this->assertSame(2, $row['modifiers_count']);
        // Only the switched-on ones are ever offered.
        $this->assertSame(1, $row['active_modifiers_count']);
        $this->assertSame(1, $row['menu_items_count']);
    }

    public function test_linking_an_item_that_is_not_ours_is_refused_not_dropped(): void
    {
        $save = fn (array $ids) => $this->actingAs($this->user, 'user')->postJson('/api/v1/catalogue/modifier-groups', [
            'name' => 'Sauces '.uniqid(),
            'selection_type' => 'multiple',
            'menu_item_ids' => $ids,
            'modifiers' => [['name' => 'Garlic mayo']],
        ]);

        // An id that is not one of this restaurant's items used to answer 201
        // and link nothing at all.
        $save([999999])->assertStatus(422)->assertJsonValidationErrors('menu_item_ids.0');

        $burger = $this->menuItem('Burger');
        $save([$burger->id])->assertCreated()->assertJsonPath('data.menu_item_ids.0', $burger->id);
    }

    public function test_searching_an_option_name_finds_the_group_it_belongs_to(): void
    {
        $this->group('Add-ons', [], [['Extra cheese', 5000, true]]);
        $this->group('Sauces', [], [['Garlic mayo', 2000, true]]);

        // Nobody looks for "Add-ons" — they look for "cheese".
        $found = $this->index('q=cheese')['data'];

        $this->assertCount(1, $found);
        $this->assertSame('Add-ons', $found[0]['name']);
    }

    public function test_the_list_can_be_filtered_by_selection_status_and_what_it_applies_to(): void
    {
        $this->group('Everywhere', ['applies_to_all' => true, 'selection_type' => 'multiple']);
        $attached = $this->group('Attached');
        $this->attach($attached, 'Burger');
        $this->group('Orphan');
        $this->group('Retired', ['is_active' => false]);

        $this->assertSame(['Everywhere'], collect($this->index('applies_to=all')['data'])->pluck('name')->all());
        $this->assertSame(['Attached'], collect($this->index('applies_to=some')['data'])->pluck('name')->all());
        $this->assertSame(
            ['Orphan', 'Retired'],
            collect($this->index('applies_to=none')['data'])->pluck('name')->sort()->values()->all(),
        );
        $this->assertSame(['Everywhere'], collect($this->index('selection_type=multiple')['data'])->pluck('name')->all());
        $this->assertSame(['Retired'], collect($this->index('is_active=0')['data'])->pluck('name')->all());
    }

    public function test_the_filters_do_not_move_the_headline_counts(): void
    {
        $this->group('Everywhere', ['applies_to_all' => true]);
        $this->group('Orphan');

        // "1 attached to nothing" has to mean one on the whole menu.
        $meta = $this->index('applies_to=all')['meta'];

        $this->assertCount(1, $this->index('applies_to=all')['data']);
        $this->assertSame(2, $meta['kpis']['total']);
        $this->assertSame(1, $meta['kpis']['unassigned']);
    }
}
