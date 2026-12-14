<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Order;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The sale history list, whose date filter is the day a sale was COMPLETED.
 *
 * A bill opened before midnight and settled after it is the later day's trade
 * — that is what the Date & time column shows and what the reports already
 * key on — so it has to be the later day here too. Open bills have no
 * completion yet and fall back to the day they were opened, or they would
 * slip out of a date range before anyone could settle them.
 */
class SaleHistoryFilterTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected User $user;
    protected Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Sale History Restaurant',
            'slug' => 'sale-history-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@sale-history.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);
        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
        $this->branch = Branch::where('tenant_id', $this->tenant->id)->firstOrFail();

        $this->actingAs($this->user, 'user');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** An order as it stood at a given moment — `openedAt` freezes created_at. */
    protected function order(int $number, string $openedAt, array $attributes = []): Order
    {
        Carbon::setTestNow($openedAt);
        $order = Order::create(array_merge([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->branch->id,
            'order_number' => $number,
            'order_type' => Order::TYPE_DINE_IN,
            'status' => Order::STATUS_COMPLETED,
            'cashier_id' => $this->user->id,
            'subtotal' => 10000,
            'total' => 10000,
        ], $attributes));
        Carbon::setTestNow();

        return $order;
    }

    public function test_a_sale_belongs_to_the_day_it_was_completed_not_the_day_it_was_opened(): void
    {
        // The table that started before midnight and was settled after it.
        $this->order(1004, '2026-09-21 12:46:25', ['completed_at' => '2026-09-22 06:49:10']);
        $this->order(1005, '2026-09-22 07:25:00', ['completed_at' => '2026-09-22 07:27:47']);
        $this->order(1003, '2026-09-21 12:45:24', ['completed_at' => '2026-09-21 12:46:45']);

        // Both of today's sales — and only those two.
        $today = $this->getJson('/api/v1/orders?from=2026-09-22&to=2026-09-22')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->assertEqualsCanonicalizing(
            [1005, 1004],
            array_column($today->json('data'), 'order_number'),
        );
        $this->assertSame(2, $today->json('meta.counts.completed'));
        $this->assertSame(2, $today->json('meta.counts.all'));

        // Yesterday is still yesterday, however it was opened.
        $yesterday = $this->getJson('/api/v1/orders?from=2026-09-21&to=2026-09-21')
            ->assertOk()
            ->assertJsonCount(1, 'data');
        $this->assertSame(1003, $yesterday->json('data.0.order_number'));

        // With no dates at all, nothing is hidden.
        $all = $this->getJson('/api/v1/orders')->assertOk()->assertJsonCount(3, 'data');
        $this->assertSame(3, $all->json('meta.counts.completed'));
    }

    public function test_an_open_bill_keeps_its_place_under_the_day_it_was_opened(): void
    {
        $this->order(1006, '2026-09-22 08:44:28', ['status' => Order::STATUS_OPEN, 'completed_at' => null]);
        $this->order(1002, '2026-09-20 12:00:00', ['status' => Order::STATUS_OPEN, 'completed_at' => null]);

        $today = $this->getJson('/api/v1/orders?from=2026-09-22&to=2026-09-22')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.order_number', 1006);

        $this->assertSame(1, $today->json('meta.counts.open'));
    }

    public function test_the_search_type_and_status_filters_still_narrow_the_list(): void
    {
        $this->order(1005, '2026-09-22 07:25:00', [
            'completed_at' => '2026-09-22 07:27:47',
            'customer_name' => 'Bilal Khan',
        ]);
        $this->order(1006, '2026-09-22 08:44:28', [
            'status' => Order::STATUS_VOIDED,
            'completed_at' => null,
            'order_type' => Order::TYPE_TAKEAWAY,
            'customer_name' => 'Ayesha',
        ]);

        $range = 'from=2026-09-22&to=2026-09-22';

        // Free text reaches the order number, the customer and the type.
        $this->getJson("/api/v1/orders?{$range}&q=1005")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.order_number', 1005);

        $this->getJson("/api/v1/orders?{$range}&q=Bilal")
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->getJson("/api/v1/orders?{$range}&q=1005")
            ->assertJsonPath('meta.counts.all', 1);

        $this->getJson("/api/v1/orders?{$range}&order_type=".Order::TYPE_TAKEAWAY)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.order_number', 1006);

        // The status tabs read their totals from the range, unfiltered by the
        // tab itself, so both rows stay counted while only one is returned.
        $voided = $this->getJson("/api/v1/orders?{$range}&status=".Order::STATUS_VOIDED)
            ->assertOk()
            ->assertJsonCount(1, 'data');
        $this->assertSame(1, $voided->json('meta.counts.voided'));
        $this->assertSame(2, $voided->json('meta.counts.all'));
    }
}
