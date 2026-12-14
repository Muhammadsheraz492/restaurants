<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * An item with no recipe has an UNKNOWN cost, not a zero one: the menu report
 * must not rate it a 100%-margin star or let it flatter the overall margin.
 */
class MenuReportCostTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Menu Report Restaurant',
            'slug' => 'menu-report',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@menu-report.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);
        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();

        $category = Category::firstOrCreate(['name' => 'Mains'], ['sort_order' => 0, 'is_active' => true]);
        $costed = MenuItem::create(['tenant_id' => $this->tenant->id, 'category_id' => $category->id, 'name' => 'Costed Burger', 'is_active' => true, 'is_available' => true]);
        $uncosted = MenuItem::create(['tenant_id' => $this->tenant->id, 'category_id' => $category->id, 'name' => 'Mystery Pizza', 'is_active' => true, 'is_available' => true]);

        // Rs 1,000 of burgers costing Rs 400, and Rs 3,000 of pizza with no recipe.
        $this->sell($costed, 100000, 40000);
        $this->sell($uncosted, 300000, 0);
    }

    protected function sell(MenuItem $item, int $price, int $cost): void
    {
        static $number = 5000;

        $order = Order::create([
            'tenant_id' => $this->tenant->id,
            'order_number' => ++$number,
            'order_type' => 'takeaway',
            'status' => Order::STATUS_COMPLETED,
            'subtotal' => $price,
            'total' => $price,
            'completed_at' => now(),
        ]);

        OrderItem::create([
            'tenant_id' => $this->tenant->id,
            'order_id' => $order->id,
            'menu_item_id' => $item->id,
            'name' => $item->name,
            'quantity' => 1,
            'unit_price' => $price,
            'unit_cost' => $cost,
            'line_total' => $price,
        ]);
    }

    protected function report(string $tab)
    {
        return $this->actingAs($this->user, 'user')
            ->getJson('/api/v1/reports/menu-reports?tab='.$tab.'&from='.now()->toDateString().'&to='.now()->toDateString())
            ->assertOk();
    }

    public function test_an_item_with_no_recipe_is_flagged_not_rated_a_star(): void
    {
        $rows = collect($this->report('performance')->json('data'))->keyBy('menu_item');

        $this->assertFalse($rows['Mystery Pizza']['cost_known']);
        $this->assertNull($rows['Mystery Pizza']['margin']);
        $this->assertNull($rows['Mystery Pizza']['recipe_cost']);
        $this->assertSame('no_recipe', $rows['Mystery Pizza']['engineering']);

        $this->assertTrue($rows['Costed Burger']['cost_known']);
        $this->assertEquals(60, $rows['Costed Burger']['margin']);
        $this->assertNotSame('no_recipe', $rows['Costed Burger']['engineering']);
    }

    public function test_the_overall_margin_covers_only_what_could_be_costed(): void
    {
        $kpis = $this->report('profitability')->json('meta.kpis');

        // 60% on the burgers — not (4,000 − 400) / 4,000 = 90% with the
        // pizza counted as free.
        $this->assertEquals(60, $kpis['margin']);
        $this->assertSame(1, $kpis['uncosted_items']);
        $this->assertSame(300000, $kpis['uncosted_revenue']);
        $this->assertSame('Costed Burger', $kpis['best_margin_item']);
    }
}
