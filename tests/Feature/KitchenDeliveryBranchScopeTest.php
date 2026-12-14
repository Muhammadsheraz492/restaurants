<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Delivery;
use App\Models\DeliveryZone;
use App\Models\Employee;
use App\Models\KitchenTicket;
use App\Models\Order;
use App\Models\Rider;
use App\Models\Station;
use App\Models\Tenant;
use App\Models\User;
use App\Services\BusinessDayService;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Kitchen and delivery setup/data must follow the selected branch. */
class KitchenDeliveryBranchScopeTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected User $user;
    protected Branch $main;
    protected Branch $second;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Kitchen Delivery Branch Restaurant',
            'slug' => 'kitchen-delivery-branch-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@kitchen-delivery-branch.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);
        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
        $this->main = Branch::where('tenant_id', $this->tenant->id)->where('code', 'MAIN')->firstOrFail();
        $this->second = Branch::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Second Branch',
            'code' => 'SECOND',
            'is_active' => true,
        ]);
        $this->user->syncBranchMemberships([$this->main->id, $this->second->id], $this->main->id);
    }

    protected function select(?Branch $branch): void
    {
        $this->actingAs($this->user->fresh(), 'user')
            ->postJson('/api/v1/me/branch', ['branch_id' => $branch?->id])
            ->assertOk();
    }

    public function test_kitchen_setup_and_board_are_isolated_by_branch(): void
    {
        $mainStation = $this->actingAs($this->user, 'user')
            ->postJson('/api/v1/kitchen/stations', ['name' => 'Branch Prep'])
            ->assertCreated()
            ->json('data');

        $this->select($this->second);
        $secondStation = $this->actingAs($this->user->fresh(), 'user')
            ->postJson('/api/v1/kitchen/stations', ['name' => 'Branch Prep'])
            ->assertCreated()
            ->json('data');

        $this->assertSame($this->main->id, $mainStation['branch_id']);
        $this->assertSame($this->second->id, $secondStation['branch_id']);

        $this->assertSame(
            [$this->second->id],
            collect($this->getJson('/api/v1/kitchen/stations')->json('data'))
                ->where('name', 'Branch Prep')->pluck('branch_id')->all(),
        );

        $date = app(BusinessDayService::class)
            ->businessDateFor($this->tenant->id, $this->second->id)
            ->toDateString();
        KitchenTicket::create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->main->id,
            'station_id' => $mainStation['id'],
            'order_number' => 1001,
            'business_date' => $date,
            'status' => KitchenTicket::STATUS_NEW,
            'display_on_board' => true,
        ]);
        KitchenTicket::create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->second->id,
            'station_id' => $secondStation['id'],
            'order_number' => 2001,
            'business_date' => $date,
            'status' => KitchenTicket::STATUS_NEW,
            'display_on_board' => true,
        ]);

        $this->assertSame(
            [2001],
            collect($this->getJson('/api/v1/kitchen/board?date='.$date)->json('data.tickets'))
                ->pluck('order_number')->all(),
        );

        $this->select($this->main);
        $this->assertSame(
            [1001],
            collect($this->getJson('/api/v1/kitchen/board?date='.$date)->json('data.tickets'))
                ->pluck('order_number')->all(),
        );
    }

    public function test_zones_and_riders_can_repeat_per_branch_but_not_cross_into_the_board(): void
    {
        $mainZone = $this->actingAs($this->user, 'user')
            ->postJson('/api/v1/delivery/zones', ['name' => 'Central', 'eta_minutes' => 30])
            ->assertCreated()
            ->json('data');

        $this->select($this->second);
        $secondZone = $this->actingAs($this->user->fresh(), 'user')
            ->postJson('/api/v1/delivery/zones', ['name' => 'Central', 'eta_minutes' => 30])
            ->assertCreated()
            ->json('data');

        $this->assertNotSame($mainZone['id'], $secondZone['id']);
        $this->assertSame(
            [$this->second->id],
            collect($this->getJson('/api/v1/delivery/zones')->json('data'))
                ->where('name', 'Central')->pluck('branch_id')->all(),
        );

        $employee = Employee::create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->main->id,
            'first_name' => 'Multi',
            'last_name' => 'Branch Rider',
            'position' => 'rider',
            'employee_type' => Employee::TYPE_FULL_TIME,
            'joining_date' => '2026-01-01',
            'is_active' => true,
        ]);
        $employee->branches()->sync([$this->main->id, $this->second->id]);

        $secondRider = $this->actingAs($this->user->fresh(), 'user')
            ->postJson('/api/v1/delivery/riders', ['employee_id' => $employee->id, 'vehicle' => 'bike'])
            ->assertCreated()
            ->json('data');

        $this->assertSame(
            [$this->second->id],
            collect($this->getJson('/api/v1/delivery/riders')->json('data'))
                ->where('rider_id', $secondRider['id'])->pluck('branch_id')->all(),
        );

        $this->select($this->main);
        $mainRider = $this->actingAs($this->user->fresh(), 'user')
            ->postJson('/api/v1/delivery/riders', ['employee_id' => $employee->id, 'vehicle' => 'bike'])
            ->assertCreated()
            ->json('data');
        $this->assertNotSame($mainRider['id'], $secondRider['id']);

        $mainOrder = Order::create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->main->id,
            'order_number' => 3001,
            'order_type' => Order::TYPE_DELIVERY,
            'status' => Order::STATUS_OPEN,
            'total' => 1000,
        ]);
        $secondOrder = Order::create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->second->id,
            'order_number' => 4001,
            'order_type' => Order::TYPE_DELIVERY,
            'status' => Order::STATUS_OPEN,
            'total' => 1000,
        ]);
        $date = now()->toDateString();
        Delivery::create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->main->id,
            'order_id' => $mainOrder->id,
            'status' => Delivery::STATUS_PENDING,
            'business_date' => $date,
            'cod_amount' => 1000,
        ]);
        Delivery::create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->second->id,
            'order_id' => $secondOrder->id,
            'status' => Delivery::STATUS_PENDING,
            'business_date' => $date,
            'cod_amount' => 1000,
        ]);

        $this->select($this->second);
        $this->assertSame(
            [4001],
            collect($this->getJson('/api/v1/delivery/runs?open_only=0')->json('data'))
                ->pluck('order_number')->all(),
        );
    }
}
