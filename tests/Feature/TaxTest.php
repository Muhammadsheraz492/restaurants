<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\MenuItem;
use App\Models\Tax;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Tax rates.
 *
 * A rate in use cannot be deleted: `tax_id` is nullOnDelete everywhere, so
 * removing one used to succeed silently and leave every item charging it
 * untaxed — the till would keep selling at the wrong price.
 */
class TaxTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Tax Test Restaurant',
            'slug' => 'tax-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@tax.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);

        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
    }

    protected function tax(string $name, float $rate = 16, bool $inclusive = false): Tax
    {
        return Tax::create(['name' => $name, 'rate' => $rate, 'is_inclusive' => $inclusive, 'is_active' => true]);
    }

    public function test_an_unused_tax_is_deleted(): void
    {
        $tax = $this->tax('Old GST');

        $this->actingAs($this->user, 'user')
            ->deleteJson("/api/v1/catalogue/taxes/{$tax->id}")
            ->assertOk();

        $this->assertNull(Tax::find($tax->id));
    }

    public function test_a_tax_charged_by_a_menu_item_cannot_be_deleted(): void
    {
        $tax = $this->tax('GST');
        $category = Category::create(['name' => 'Mains', 'sort_order' => 0, 'is_active' => true]);

        $item = MenuItem::create([
            'category_id' => $category->id,
            'tax_id' => $tax->id,
            'name' => 'Biryani',
            'is_active' => true,
        ]);

        $this->actingAs($this->user, 'user')
            ->deleteJson("/api/v1/catalogue/taxes/{$tax->id}")
            ->assertStatus(422);

        // The item keeps its tax rather than quietly becoming untaxed.
        $this->assertSame($tax->id, $item->fresh()->tax_id);
    }

    public function test_the_list_reports_usage_and_its_kpis(): void
    {
        $used = $this->tax('GST');
        $this->tax('Service charge', 5, true);
        $category = Category::create(['name' => 'Mains', 'sort_order' => 0, 'is_active' => true]);

        MenuItem::create([
            'category_id' => $category->id,
            'tax_id' => $used->id,
            'name' => 'Biryani',
            'is_active' => true,
        ]);

        $body = $this->actingAs($this->user, 'user')
            ->getJson('/api/v1/catalogue/taxes')
            ->assertOk()
            ->json();

        $this->assertSame(2, $body['meta']['kpis']['total']);
        $this->assertSame(1, $body['meta']['kpis']['in_use']);
        $this->assertSame(1, $body['meta']['kpis']['inclusive']);

        $rows = collect($body['data']);
        $this->assertSame(1, $rows->firstWhere('name', 'GST')['usage_count']);
        $this->assertSame(0, $rows->firstWhere('name', 'Service charge')['usage_count']);
        // The flag that decides what the customer pays, stated in words.
        $this->assertSame('5% included', $rows->firstWhere('name', 'Service charge')['rate_label']);
    }

    public function test_the_list_can_be_filtered(): void
    {
        $this->tax('GST');
        $this->tax('Service charge', 5, true);

        $inclusive = $this->actingAs($this->user, 'user')
            ->getJson('/api/v1/catalogue/taxes?type=inclusive')
            ->assertOk()
            ->json('data');

        $this->assertCount(1, $inclusive);
        $this->assertSame('Service charge', $inclusive[0]['name']);
    }
}
