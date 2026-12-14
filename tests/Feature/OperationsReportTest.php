<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Delivery;
use App\Models\DeliveryZone;
use App\Models\DiningTable;
use App\Models\Floor;
use App\Models\KitchenTicket;
use App\Models\Order;
use App\Models\Rider;
use App\Models\Station;
use App\Models\TableSession;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OperationsReportTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected User $user;
    protected Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Operations Reports Restaurant',
            'slug' => 'operations-reports-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@operations-reports.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);
        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
        $this->branch = Branch::where('tenant_id', $this->tenant->id)->firstOrFail();
    }

    public function test_combined_operations_endpoints_return_their_underlying_report_data(): void
    {
        $date = now()->toDateString();
        $started = now()->subMinutes(45);
        $finished = now()->subMinutes(5);

        $floor = Floor::create([
            'tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id,
            'name' => 'Main floor', 'is_active' => true,
        ]);
        $table = DiningTable::create([
            'tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'floor_id' => $floor->id,
            'number' => 'T1', 'status' => DiningTable::STATUS_FREE, 'is_active' => true,
        ]);
        $tableOrder = Order::create([
            'tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'order_number' => 2001,
            'order_type' => Order::TYPE_DINE_IN, 'status' => Order::STATUS_COMPLETED,
            'dining_table_id' => $table->id, 'subtotal' => 10000, 'discount_total' => 500,
            'total' => 10450, 'completed_at' => $finished,
        ]);
        $tableSession = TableSession::create([
            'tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'dining_table_id' => $table->id,
            'covers' => 3, 'status' => TableSession::STATUS_CLOSED, 'business_date' => $date,
            'seated_at' => $started, 'closed_at' => $finished,
        ]);
        $tableOrder->update(['table_session_id' => $tableSession->id]);

        $zone = DeliveryZone::create(['tenant_id' => $this->tenant->id, 'name' => 'Central', 'is_active' => true]);
        $rider = Rider::create(['tenant_id' => $this->tenant->id, 'name' => 'Rider One', 'is_active' => true]);
        $deliveryOrder = Order::create([
            'tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'order_number' => 2002,
            'order_type' => Order::TYPE_DELIVERY, 'status' => Order::STATUS_COMPLETED,
            'subtotal' => 20000, 'total' => 20000, 'completed_at' => $finished,
        ]);
        Delivery::create([
            'tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'order_id' => $deliveryOrder->id,
            'rider_id' => $rider->id, 'delivery_zone_id' => $zone->id, 'status' => Delivery::STATUS_DELIVERED,
            'business_date' => $date, 'dispatched_at' => $started, 'delivered_at' => $finished,
        ]);

        $station = Station::create([
            'tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id,
            'name' => 'Grill', 'is_active' => true,
        ]);
        KitchenTicket::create([
            'tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'station_id' => $station->id,
            'order_id' => $tableOrder->id, 'order_number' => 2001, 'order_type' => Order::TYPE_DINE_IN,
            'business_date' => $date, 'status' => KitchenTicket::STATUS_BUMPED,
            'prep_started_at' => $started, 'bumped_at' => $finished,
        ]);
        KitchenTicket::create([
            'tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'station_id' => $station->id,
            'order_id' => $tableOrder->id, 'order_number' => 2001, 'order_type' => Order::TYPE_DINE_IN,
            'business_date' => $date, 'status' => KitchenTicket::STATUS_NEW,
            'display_on_board' => false,
        ]);

        $this->actingAs($this->user, 'user');

        $this->getJson("/api/v1/reports/operations/tables?from={$date}&to={$date}")
            ->assertOk()->assertJsonPath('data.summary.dine_in_orders', 1)->assertJsonPath('data.summary.guests_served', 3);
        $this->getJson("/api/v1/reports/operations/delivery?from={$date}&to={$date}")
            ->assertOk()->assertJsonPath('data.summary.delivery_orders', 1)->assertJsonPath('data.summary.completed_deliveries', 1);
        $this->getJson("/api/v1/reports/operations/kitchen?from={$date}&to={$date}")
            ->assertOk()->assertJsonCount(1, 'data.tickets')->assertJsonPath('data.summary.tickets', 1)->assertJsonPath('data.summary.average_prep_seconds', 2400);
    }
}
