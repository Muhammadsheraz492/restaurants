<?php

namespace Tests\Feature;

use App\Models\CashMovement;
use App\Models\Customer;
use App\Models\DeliveryZone;
use App\Models\DiningTable;
use App\Models\Floor;
use App\Models\Order;
use App\Models\RegisterSession;
use App\Models\Rider;
use App\Models\User;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Terminal reads and petty-cash sessions must stay inside the selected branch. */
class TerminalBranchScopeTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;
    protected int $tenantId;
    protected $main;
    protected $second;

    protected function setUp(): void
    {
        parent::setUp();

        $tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Terminal Branch Restaurant',
            'slug' => 'terminal-branch-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@terminal-branch.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($tenant->id);
        $this->tenantId = $tenant->id;
        $this->admin = User::where('tenant_id', $tenant->id)->firstOrFail();
        $this->main = $this->admin->branch()->firstOrFail();
        $this->second = $this->main->replicate();
        $this->second->name = 'Second Branch';
        $this->second->code = 'SECOND';
        $this->second->save();
        $this->admin->syncBranchMemberships([$this->main->id, $this->second->id], $this->main->id);
    }

    public function test_terminal_reads_and_petty_cash_follow_the_selected_branch(): void
    {
        $cashier = User::create([
            'tenant_id' => $this->tenantId,
            // Deliberately keep the legacy/default branch on Main. The selected
            // navigation branch must win when a drawer is opened.
            'branch_id' => $this->main->id,
            'current_branch_id' => $this->main->id,
            'name' => 'Multi Branch Cashier',
            'email' => 'cashier@terminal-branch.test',
            'password' => 'password',
            'is_active' => true,
        ]);
        $cashier->syncBranchMemberships([$this->main->id, $this->second->id], $this->main->id);

        $mainFloor = Floor::create([
            'tenant_id' => $this->tenantId,
            'branch_id' => $this->main->id,
            'name' => 'Main Floor',
            'sort_order' => 1,
            'is_active' => true,
        ]);
        $secondFloor = Floor::create([
            'tenant_id' => $this->tenantId,
            'branch_id' => $this->second->id,
            'name' => 'Second Floor',
            'sort_order' => 1,
            'is_active' => true,
        ]);

        $mainTable = DiningTable::create([
            'tenant_id' => $this->tenantId,
            'branch_id' => $this->main->id,
            'floor_id' => $mainFloor->id,
            'number' => 'M1',
            'seats' => 4,
            'status' => DiningTable::STATUS_FREE,
            'is_active' => true,
        ]);
        $secondTable = DiningTable::create([
            'tenant_id' => $this->tenantId,
            'branch_id' => $this->second->id,
            'floor_id' => $secondFloor->id,
            'number' => 'S1',
            'seats' => 4,
            'status' => DiningTable::STATUS_FREE,
            'is_active' => true,
        ]);

        $mainZone = DeliveryZone::create([
            'tenant_id' => $this->tenantId,
            'branch_id' => $this->main->id,
            'name' => 'Main Zone',
            'code' => 'MAIN-ZONE',
            'eta_minutes' => 30,
            'is_active' => true,
        ]);
        $secondZone = DeliveryZone::create([
            'tenant_id' => $this->tenantId,
            'branch_id' => $this->second->id,
            'name' => 'Second Zone',
            'code' => 'SECOND-ZONE',
            'eta_minutes' => 30,
            'is_active' => true,
        ]);
        $mainRider = Rider::create([
            'tenant_id' => $this->tenantId,
            'branch_id' => $this->main->id,
            'name' => 'Main Rider',
            'vehicle' => Rider::VEHICLE_BIKE,
            'is_active' => true,
        ]);
        $secondRider = Rider::create([
            'tenant_id' => $this->tenantId,
            'branch_id' => $this->second->id,
            'name' => 'Second Rider',
            'vehicle' => Rider::VEHICLE_BIKE,
            'is_active' => true,
        ]);

        $mainCustomer = Customer::create([
            'tenant_id' => $this->tenantId,
            'branch_id' => $this->main->id,
            'code' => 'CUS-MAIN',
            'phone' => '03001234567',
            'name' => 'Main Customer',
            'is_active' => true,
        ]);
        $secondCustomer = Customer::create([
            'tenant_id' => $this->tenantId,
            'branch_id' => $this->second->id,
            'code' => 'CUS-SECOND',
            'phone' => '03007654321',
            'name' => 'Second Customer',
            'is_active' => true,
        ]);

        $mainOrder = Order::create([
            'tenant_id' => $this->tenantId,
            'branch_id' => $this->main->id,
            'order_number' => 10001,
            'order_type' => Order::TYPE_TAKEAWAY,
            'status' => Order::STATUS_COMPLETED,
            'customer_id' => $mainCustomer->id,
            'customer_name' => $mainCustomer->name,
            'total' => 1000,
        ]);
        $secondOrder = Order::create([
            'tenant_id' => $this->tenantId,
            'branch_id' => $this->second->id,
            'order_number' => 20001,
            'order_type' => Order::TYPE_TAKEAWAY,
            'status' => Order::STATUS_COMPLETED,
            'customer_id' => $secondCustomer->id,
            'customer_name' => $secondCustomer->name,
            'total' => 2000,
        ]);

        $mainSession = RegisterSession::create([
            'tenant_id' => $this->tenantId,
            'branch_id' => $this->main->id,
            'cashier_id' => $this->admin->id,
            'opened_by' => $this->admin->id,
            'business_date' => '2026-10-01',
            'status' => RegisterSession::STATUS_PENDING,
            'opening_float' => 1000,
            'opened_at' => now(),
        ]);
        CashMovement::create([
            'tenant_id' => $this->tenantId,
            'branch_id' => $this->main->id,
            'register_session_id' => $mainSession->id,
            'type' => CashMovement::TYPE_CASH_IN,
            'direction' => CashMovement::DIRECTION_IN,
            'amount' => 100,
            'created_by' => $this->admin->id,
        ]);

        $this->select($this->second);

        $opened = $this->actingAs($this->admin->fresh(), 'user')
            ->postJson('/api/v1/register/sessions', [
                'cashier_id' => $cashier->id,
                'opening_float' => 5000,
            ])
            ->assertCreated()
            ->assertJsonPath('data.branch_id', $this->second->id)
            ->assertJsonPath('data.branch', $this->second->name)
            ->json('data');
        $secondSessionId = $opened['id'];

        CashMovement::create([
            'tenant_id' => $this->tenantId,
            'branch_id' => $this->second->id,
            'register_session_id' => $secondSessionId,
            'type' => CashMovement::TYPE_CASH_IN,
            'direction' => CashMovement::DIRECTION_IN,
            'amount' => 200,
            'created_by' => $this->admin->id,
        ]);

        $this->assertBranchIds('/api/v1/orders', [$secondOrder->id], 'id');
        $this->assertBranchIds('/api/v1/customers', [$secondCustomer->id], 'id');
        $this->assertBranchIds('/api/v1/tables', [$secondTable->id], 'id');
        $this->assertBranchIds('/api/v1/delivery/zones', [$secondZone->id], 'id');
        $this->assertBranchIds('/api/v1/delivery/riders', [$secondRider->id], 'rider_id');

        $this->assertJsonCollection('/api/v1/register/sessions', [$this->second->id], 'branch_id');
        $this->getJson("/api/v1/register/sessions/{$secondSessionId}/movements")
            ->assertOk()
            ->assertJsonPath('data.0.branch_id', $this->second->id)
            ->assertJsonPath('data.0.branch', $this->second->name);

        $this->getJson('/api/v1/orders')
            ->assertJsonPath('data.0.id', $secondOrder->id)
            ->assertJsonPath('data.0.branch', $this->second->name)
            ->assertJsonMissing(['id' => $mainOrder->id]);
        $this->assertNotSame($mainTable->id, $secondTable->id);
        $this->assertNotSame($mainZone->id, $secondZone->id);
        $this->assertNotSame($mainRider->id, $secondRider->id);
    }

    protected function select($branch): void
    {
        $this->actingAs($this->admin->fresh(), 'user')
            ->postJson('/api/v1/me/branch', ['branch_id' => $branch->id])
            ->assertOk();
    }

    protected function assertBranchIds(string $uri, array $expected, string $key): void
    {
        $response = $this->getJson($uri)->assertOk();
        $actual = collect($response->json('data'))->pluck($key)->all();

        $this->assertSame($expected, $actual, $uri);
    }

    protected function assertJsonCollection(string $uri, array $expected, string $key): void
    {
        $response = $this->getJson($uri)->assertOk();
        $actual = collect($response->json('data'))->pluck($key)->all();

        $this->assertSame($expected, $actual, $uri);
    }
}
