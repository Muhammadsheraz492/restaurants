<?php

namespace Tests\Feature;

use App\Models\Approval;
use App\Models\Branch;
use App\Models\Order;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * RPT-005: a late Pakistan-time sale must remain on the same local business
 * date even though its stored timestamp is on the following UTC boundary.
 */
class Rpt005BusinessDateTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected User $user;
    protected Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'RPT-005 Restaurant',
            'slug' => 'rpt-005-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@rpt-005.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);
        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
        $this->branch = Branch::where('tenant_id', $this->tenant->id)->firstOrFail();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_late_local_sales_stay_on_the_local_business_date_everywhere(): void
    {
        // 18:45 UTC is 23:45 PKT on 3 October. The next UTC date starts at
        // 00:00 UTC, but the restaurant is still on 3 October locally.
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-03 18:45:00', 'UTC'));

        $morning = $this->orderAt('2026-10-03 04:00:00', 1000, Order::STATUS_COMPLETED);
        $lateOne = $this->orderAt('2026-10-03 17:51:00', 2000, Order::STATUS_COMPLETED);
        $lateTwo = $this->orderAt('2026-10-03 18:22:00', 3000, Order::STATUS_COMPLETED);
        $voidOne = $this->orderAt('2026-10-03 18:25:00', 4000, Order::STATUS_VOIDED);
        $voidTwo = $this->orderAt('2026-10-03 18:30:00', 5000, Order::STATUS_VOIDED);

        foreach ([$voidOne, $voidTwo] as $voided) {
            Approval::create([
                'tenant_id' => $this->tenant->id,
                'branch_id' => $this->branch->id,
                'action' => Approval::ACTION_VOID_ORDER,
                'requested_by' => $this->user->id,
                'approved_by' => $this->user->id,
                'reason' => 'RPT-005 regression test',
                'approvable_type' => Order::class,
                'approvable_id' => $voided->id,
                'approved_at' => $voided->created_at,
            ])->forceFill([
                'created_at' => $voided->created_at,
            ])->saveQuietly();
        }

        $this->actingAs($this->user, 'user');

        $dashboard = $this->getJson('/api/v1/dashboard')
            ->assertOk()
            ->json('data');

        $this->assertSame('2026-10-03', $dashboard['business_date']);
        $this->assertSame(3, $dashboard['sales']['orders']);
        $this->assertSame(2, $dashboard['sales']['voided']);
        $hourly = collect($dashboard['hourly']['points']);
        $this->assertSame(1, $hourly->firstWhere('hour', 22)['orders']);
        $this->assertSame(1, $hourly->firstWhere('hour', 23)['orders']);
        $this->assertContains($lateTwo->id, collect($dashboard['recent_orders'])->pluck('id')->all());

        $overview = $this->getJson('/api/v1/reports/sales-overview?from=2026-10-03&to=2026-10-03')
            ->assertOk()
            ->json();

        $this->assertSame(3, $overview['data'][0]['orders']);
        $this->assertSame(6000, $overview['meta']['totals']['net_sales']);
        $this->assertSame('2026-10-03', $overview['data'][0]['day']);

        $history = $this->getJson('/api/v1/orders?from=2026-10-03&to=2026-10-03')
            ->assertOk()
            ->json();

        $historyIds = collect($history['data'])->pluck('id')->all();
        $this->assertContains($lateOne->id, $historyIds);
        $this->assertContains($lateTwo->id, $historyIds);
        $this->assertSame('2026-10-03 23:22:00', collect($history['data'])
            ->firstWhere('id', $lateTwo->id)['completed_at']);
        $this->assertSame(2, $history['meta']['counts']['voided']);

        $voids = $this->getJson('/api/v1/reports/voids-by-cashier?from=2026-10-03&to=2026-10-03')
            ->assertOk()
            ->json('data');

        $this->assertSame(2, collect($voids)->sum('count'));

        // The next local date must not contain the 3 October evening sales.
        $this->assertSame([], $this->getJson('/api/v1/reports/sales-overview?from=2026-10-04&to=2026-10-04')
            ->assertOk()
            ->json('data'));
        $this->assertSame([], $this->getJson('/api/v1/orders?from=2026-10-04&to=2026-10-04')
            ->assertOk()
            ->json('data'));
    }

    protected function orderAt(string $utcTime, int $amount, string $status): Order
    {
        $at = CarbonImmutable::parse($utcTime, 'UTC');

        $order = Order::create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->branch->id,
            'order_number' => Order::query()->count() + 1001,
            'order_type' => Order::TYPE_TAKEAWAY,
            'status' => $status,
            'cashier_id' => $this->user->id,
            'subtotal' => $amount,
            'discount_total' => 0,
            'tax_total' => 0,
            'total' => $amount,
            'completed_at' => $status === Order::STATUS_COMPLETED ? $at : null,
            'voided_at' => $status === Order::STATUS_VOIDED ? $at : null,
        ]);

        $order->forceFill([
            'created_at' => $at,
            'updated_at' => $at,
        ])->saveQuietly();

        return $order->refresh();
    }
}
