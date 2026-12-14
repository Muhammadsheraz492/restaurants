<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\User;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TablesBranchScopeTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Branch $mainBranch;

    protected function setUp(): void
    {
        parent::setUp();

        $tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Tables Branch Restaurant',
            'slug' => 'tables-branch-scope',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@tables-branch.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($tenant->id);
        $this->user = User::where('tenant_id', $tenant->id)->firstOrFail();
        $this->mainBranch = Branch::where('tenant_id', $tenant->id)->where('code', 'MAIN')->firstOrFail();
    }

    public function test_floor_tables_plan_and_sessions_follow_the_selected_branch(): void
    {
        $second = Branch::create([
            'tenant_id' => $this->mainBranch->tenant_id,
            'name' => 'Second Dining Room',
            'code' => 'SECOND',
            'is_active' => true,
        ]);

        $this->actingAs($this->user, 'user');

        $mainFloor = $this->postJson('/api/v1/tables/floors', ['name' => 'Dining Room'])
            ->assertCreated()
            ->json('data.id');

        $this->postJson('/api/v1/me/branch', ['branch_id' => $second->id])->assertOk();

        $secondFloor = $this->postJson('/api/v1/tables/floors', ['name' => 'Dining Room'])
            ->assertCreated()
            ->assertJsonPath('data.branch_id', $second->id)
            ->json('data.id');

        $secondTable = $this->postJson('/api/v1/tables', [
            'floor_id' => $secondFloor,
            'number' => 'T1',
        ])->assertCreated()
            ->assertJsonPath('data.branch_id', $second->id)
            ->json('data.id');

        $this->getJson('/api/v1/tables/floors')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.branch_id', $second->id);

        $this->getJson('/api/v1/tables')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $secondTable)
            ->assertJsonPath('data.0.branch', 'Second Dining Room');

        $this->postJson('/api/v1/table-sessions', ['dining_table_id' => $secondTable, 'covers' => 2])
            ->assertCreated()
            ->assertJsonPath('data.branch_id', $second->id);

        $this->postJson('/api/v1/me/branch', ['branch_id' => $this->mainBranch->id])->assertOk();

        $mainTable = $this->postJson('/api/v1/tables', [
            'floor_id' => $mainFloor,
            'number' => 'T1',
        ])->assertCreated()
            ->assertJsonPath('data.branch_id', $this->mainBranch->id)
            ->json('data.id');

        $this->getJson('/api/v1/tables')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $mainTable)
            ->assertJsonPath('data.0.branch', $this->mainBranch->name);

        $this->getJson('/api/v1/table-sessions')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->postJson('/api/v1/me/branch', ['branch_id' => null])->assertOk();

        $this->getJson('/api/v1/tables/plan')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.branch', 'All branches');

        $this->postJson('/api/v1/tables', [
            'floor_id' => $mainFloor,
            'number' => 'T2',
        ])->assertStatus(422)
            ->assertJsonPath('message', 'Select a specific branch before creating or updating records.');
    }
}
