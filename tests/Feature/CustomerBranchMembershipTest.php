<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Customer;
use App\Services\CustomerLedgerService;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomerBranchMembershipTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;
    protected Branch $mainBranch;
    protected Branch $secondBranch;

    protected function setUp(): void
    {
        parent::setUp();

        $tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Customer Branch Restaurant',
            'slug' => 'customer-branch-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@customer-branch.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($tenant->id);
        $this->user = User::where('tenant_id', $tenant->id)->firstOrFail();
        $this->mainBranch = Branch::where('tenant_id', $tenant->id)->where('code', 'MAIN')->firstOrFail();
        $this->secondBranch = Branch::create([
            'tenant_id' => $tenant->id,
            'name' => 'Second Kitchen',
            'code' => 'SECOND',
            'is_active' => true,
        ]);
    }

    public function test_one_customer_can_be_shared_while_balances_follow_the_active_branch(): void
    {
        $response = $this->actingAs($this->user, 'user')->postJson('/api/v1/customers', [
            'name' => 'Shared Customer',
            'phone' => '03001234567',
            'branch_ids' => [$this->mainBranch->id, $this->secondBranch->id],
        ])->assertCreated();

        $customer = Customer::findOrFail($response->json('data.id'));

        $this->assertEqualsCanonicalizing(
            [$this->mainBranch->id, $this->secondBranch->id],
            $customer->branches()->pluck('branches.id')->all(),
        );
        $this->assertSame($this->mainBranch->id, (int) $customer->branch_id);

        $ledger = app(CustomerLedgerService::class);
        $ledger->debit($customer, [
            'event' => 'sale',
            'amount' => 10_000,
            'transaction_date' => now()->toDateString(),
            'branch_id' => $this->mainBranch->id,
        ]);
        $ledger->debit($customer, [
            'event' => 'sale',
            'amount' => 25_000,
            'transaction_date' => now()->toDateString(),
            'branch_id' => $this->secondBranch->id,
        ]);

        $this->actingAs($this->user->fresh(), 'user')
            ->postJson('/api/v1/me/branch', ['branch_id' => $this->secondBranch->id])
            ->assertOk();

        $secondView = $this->getJson('/api/v1/customers')->assertOk();
        $secondRow = collect($secondView->json('data'))->firstWhere('id', $customer->id);

        $this->assertSame(25_000, $secondRow['current_balance']);
        $this->assertEqualsCanonicalizing(
            [$this->mainBranch->id, $this->secondBranch->id],
            $secondRow['branch_ids'],
        );

        $this->getJson("/api/v1/customers/{$customer->id}/statement")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.debit', 25_000)
            ->assertJsonPath('meta.closing', 25_000);

        $this->postJson('/api/v1/me/branch', ['branch_id' => null])->assertOk();

        $allBranches = $this->getJson('/api/v1/customers')->assertOk();
        $allRow = collect($allBranches->json('data'))->firstWhere('id', $customer->id);

        $this->assertSame(35_000, $allRow['current_balance']);
        $this->assertEqualsCanonicalizing(
            [$this->mainBranch->id, $this->secondBranch->id],
            $allRow['branch_ids'],
        );
    }

    public function test_creating_a_customer_in_all_branches_returns_a_branch_error(): void
    {
        $this->actingAs($this->user, 'user')
            ->postJson('/api/v1/me/branch', ['branch_id' => null])
            ->assertOk();

        $this->postJson('/api/v1/customers', [
            'name' => 'Needs a Branch',
            'phone' => '03007654321',
        ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Select a specific branch before creating or updating records.');
    }

    public function test_customer_receipt_numbers_are_unique_across_branches(): void
    {
        $customer = $this->actingAs($this->user, 'user')
            ->postJson('/api/v1/customers', [
                'name' => 'Receipt Customer',
                'phone' => '03007654321',
                'branch_ids' => [$this->mainBranch->id, $this->secondBranch->id],
            ])
            ->assertCreated()
            ->json('data.id');

        $this->actingAs($this->user, 'user')
            ->postJson('/api/v1/customer-payments', [
                'customer_id' => $customer,
                'amount' => 5_000,
                'method' => 'cash',
            ])
            ->assertCreated()
            ->assertJsonPath('data.number', 'CRCT-000001');

        $this->actingAs($this->user->fresh(), 'user')
            ->postJson('/api/v1/me/branch', ['branch_id' => $this->secondBranch->id])
            ->assertOk();

        $this->actingAs($this->user->fresh(), 'user')
            ->postJson('/api/v1/customer-payments', [
                'customer_id' => $customer,
                'amount' => 5_000,
                'method' => 'cash',
            ])
            ->assertCreated()
            ->assertJsonPath('data.number', 'CRCT-000002');
    }
}
