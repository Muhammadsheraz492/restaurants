<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Order;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Lists page on the server, so the oldest record is as reachable as the
 * newest — and the figures above a list still cover all of it.
 */
class PagedListTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Paged Restaurant',
            'slug' => 'paged',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@paged.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);
        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
    }

    /** `$count` completed orders of Rs 1…$count, oldest first. */
    protected function orders(int $count): void
    {
        for ($i = 1; $i <= $count; $i++) {
            Order::create([
                'tenant_id' => $this->tenant->id,
                'order_number' => 1000 + $i,
                'order_type' => 'takeaway',
                'status' => Order::STATUS_COMPLETED,
                'cashier_id' => $this->user->id,
                'subtotal' => $i * 100,
                'total' => $i * 100,
                'completed_at' => now()->subMinutes($count - $i),
            ]);
        }
    }

    protected function list(array $query)
    {
        return $this->actingAs($this->user, 'user')->getJson('/api/v1/orders?'.http_build_query($query))->assertOk();
    }

    public function test_every_order_is_reachable_a_page_at_a_time(): void
    {
        $this->orders(230);

        $last = $this->list(['page' => 10, 'per_page' => 25]);
        $last->assertJsonPath('meta.pagination.total', 230)
            ->assertJsonPath('meta.pagination.last_page', 10)
            ->assertJsonCount(5, 'data');

        // Newest first, so the last page ends on the very first order.
        $this->assertSame(1001, collect($last->json('data'))->last()['order_number']);

        // Counts and takings cover all 230, not the 25 on screen.
        $first = $this->list(['page' => 1, 'per_page' => 25]);
        $first->assertJsonPath('meta.counts.all', 230)
            ->assertJsonPath('meta.takings', 100 * 230 * 231 / 2);
    }

    public function test_the_server_sorts_by_what_the_screen_asks_and_nothing_else(): void
    {
        $this->orders(30);

        $dearest = $this->list(['page' => 1, 'per_page' => 5, 'sort' => 'total', 'dir' => 'desc']);
        $this->assertSame(3000, $dearest->json('data.0.total'));

        // An unknown sort key is ignored — the list keeps its own order.
        $this->list(['page' => 1, 'per_page' => 5, 'sort' => 'id; drop table orders', 'dir' => 'desc'])
            ->assertJsonPath('data.0.order_number', 1030);

        // Page size is capped.
        $this->list(['page' => 1, 'per_page' => 5000])->assertJsonPath('meta.pagination.per_page', 100);
    }

    public function test_a_caller_that_does_not_ask_for_a_page_gets_the_old_list(): void
    {
        $this->orders(3);

        $this->list([])->assertJsonCount(3, 'data')->assertJsonPath('meta.pagination', null);
    }

    public function test_customers_page_too(): void
    {
        foreach (range(1, 30) as $i) {
            Customer::create(['phone' => '0300'.str_pad((string) $i, 7, '0', STR_PAD_LEFT), 'name' => sprintf('Guest %02d', $i)]);
        }

        $this->actingAs($this->user, 'user')->getJson('/api/v1/customers?page=2&per_page=25&status=')
            ->assertOk()
            ->assertJsonPath('meta.pagination.total', 30)
            ->assertJsonCount(5, 'data');
    }
}
