<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Combo;
use App\Models\ComboSlotOption;
use App\Models\InventoryItem;
use App\Models\MenuItem;
use App\Models\MenuItemVariant;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Bad input gets a 422 that says what to fix — never a 500, and never a
 * silently wrong number: a unit that cannot convert, a count line with the
 * wrong field, a recipe line that would put stock back, a combo option
 * discount that would give the combo away.
 */
class InputLimitsTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Input Limits Restaurant',
            'slug' => 'input-limits',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@input-limits.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);

        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
    }

    protected function unit(string $code): Unit
    {
        return Unit::where('code', $code)->firstOrFail();
    }

    protected function flour(): InventoryItem
    {
        return InventoryItem::create([
            'name' => 'Flour',
            'sku' => 'FLR',
            'base_unit_id' => $this->unit('g')->id,
            'cost_per_base_unit' => 1,
            'on_hand_base' => 0,
            'is_active' => true,
        ]);
    }

    protected function variant(string $name, int $price): MenuItemVariant
    {
        $category = Category::firstOrCreate(['name' => 'Mains'], ['sort_order' => 0, 'is_active' => true]);
        $item = MenuItem::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $category->id,
            'name' => $name, 'is_active' => true, 'is_available' => true,
        ]);

        return MenuItemVariant::create([
            'tenant_id' => $this->tenant->id, 'menu_item_id' => $item->id,
            'name' => 'Regular', 'price' => $price, 'is_default' => true, 'sort_order' => 0,
        ]);
    }

    /* ---- BUG-034 ---------------------------------------------------------- */

    public function test_a_unit_that_cannot_convert_is_a_422_not_a_500(): void
    {
        $supplier = Supplier::create(['name' => 'Mill', 'code' => Supplier::nextCode(), 'payment_terms_days' => 0, 'is_active' => true]);
        $flour = $this->flour();
        // Millilitres of something weighed in grams.
        $ml = $this->unit('ml')->id;

        $this->actingAs($this->user, 'user')->postJson('/api/v1/purchasing/purchase-orders', [
            'supplier_id' => $supplier->id,
            'lines' => [['inventory_item_id' => $flour->id, 'unit_id' => $ml, 'quantity' => 5, 'unit_price' => 100]],
        ])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'Cannot convert ml to g'));

        $this->actingAs($this->user, 'user')->postJson('/api/v1/inventory/wastages', [
            'lines' => [['inventory_item_id' => $flour->id, 'unit_id' => $ml, 'quantity' => 5, 'reason_code' => 'spoilage']],
        ])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'Cannot convert ml to g'));
    }

    public function test_a_count_line_without_its_counted_quantity_is_refused(): void
    {
        $this->flour();

        $count = $this->actingAs($this->user, 'user')
            ->postJson('/api/v1/inventory/stock-counts', [])
            ->assertCreated()
            ->json('data');

        $lineId = $count['lines'][0]['id'];
        $save = fn (array $line) => $this->actingAs($this->user, 'user')
            ->putJson("/api/v1/inventory/stock-counts/{$count['id']}", ['lines' => [['id' => $lineId] + $line]]);

        $save(['counted' => 5])->assertStatus(422)->assertJsonValidationErrors('lines.0.counted_base');
        $save(['counted_base' => -1])->assertStatus(422)->assertJsonValidationErrors('lines.0.counted_base');

        $save(['counted_base' => 5])->assertOk();
        // Null still clears a line back to uncounted.
        $save(['counted_base' => null])->assertOk();
    }

    /* ---- BUG-035 ---------------------------------------------------------- */

    public function test_a_recipe_line_must_use_more_than_nothing(): void
    {
        $variant = $this->variant('Bread', 20000);
        $flour = $this->flour();
        $save = fn ($quantity) => $this->actingAs($this->user, 'user')->putJson("/api/v1/catalogue/variants/{$variant->id}/recipe", [
            'lines' => [['inventory_item_id' => $flour->id, 'unit_id' => $this->unit('g')->id, 'quantity' => $quantity]],
        ]);

        $save(-10)->assertStatus(422)->assertJsonValidationErrors('lines.0.quantity');
        $save(0)->assertStatus(422)->assertJsonValidationErrors('lines.0.quantity');
        $save(250)->assertOk();
    }

    /* ---- BUG-036 ---------------------------------------------------------- */

    protected function combo(array $deltas, int $price = 110000, array $slot = [])
    {
        $options = array_map(fn ($delta) => [
            'menu_item_variant_id' => $this->variant('Drink '.uniqid(), 20000)->id,
            'price_delta' => $delta,
        ], $deltas);

        return $this->actingAs($this->user, 'user')->postJson('/api/v1/pricing/combos', [
            'name' => 'Meal Deal',
            'price' => $price,
            'slots' => [['name' => 'Drink', 'options' => $options] + $slot],
        ]);
    }

    public function test_a_combo_upgrade_cannot_be_negative(): void
    {
        // PRC-004: a negative "upgrade" was a silent discount with no rule
        // behind it. Upgrades are 0 or more, like modifier option prices.
        $this->combo([0, -10000])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['slots.0.options.1.price_delta' => 'The upgrade must be 0 or more.']);
        $this->combo([0, -40000])->assertStatus(422);

        // No upgrade and a real upgrade are fine.
        $this->combo([0, 15000])->assertCreated();
    }

    public function test_repricing_a_combo_is_checked_against_its_existing_options(): void
    {
        $id = $this->combo([0, 0])->assertCreated()->json('data.id');

        // A combo saved before PRC-004 may still carry a Rs 500-off option.
        ComboSlotOption::whereHas('slot', fn ($q) => $q->where('combo_id', $id))
            ->orderByDesc('id')->firstOrFail()->forceFill(['price_delta' => -50000])->save();

        // Dropping the price to Rs 400 leaves the Rs 500-off option making it free.
        $this->actingAs($this->user, 'user')->putJson("/api/v1/pricing/combos/{$id}", [
            'name' => 'Meal Deal',
            'price' => 40000,
        ])->assertStatus(422)->assertJsonValidationErrors('slots');

        $this->assertSame(110000, (int) Combo::findOrFail($id)->getRawOriginal('price'));
    }
}
