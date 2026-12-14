<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Floor;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DiningTableUniquenessTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $user;

    protected Floor $floor;

    protected Floor $otherFloor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Table Number Restaurant',
            'slug' => 'table-number',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@table-number.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);

        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
        $branch = Branch::where('tenant_id', $this->tenant->id)->firstOrFail();

        $this->floor = Floor::create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $branch->id,
            'name' => 'Main floor',
            'sort_order' => 0,
            'is_active' => true,
        ]);

        $this->otherFloor = Floor::create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $branch->id,
            'name' => 'Terrace',
            'sort_order' => 1,
            'is_active' => true,
        ]);
    }

    protected function payload(int $floorId, string $number = 'T1'): array
    {
        return [
            'floor_id' => $floorId,
            'number' => $number,
            'seats' => 4,
            'shape' => 'square',
            'is_active' => true,
        ];
    }

    public function test_table_numbers_are_unique_on_each_floor_and_updates_are_checked(): void
    {
        $first = $this->actingAs($this->user, 'user')
            ->postJson('/api/v1/tables', $this->payload($this->floor->id))
            ->assertCreated()
            ->json('data.id');

        $second = $this->actingAs($this->user, 'user')
            ->postJson('/api/v1/tables', $this->payload($this->floor->id, 'T2'))
            ->assertCreated()
            ->json('data.id');

        $this->actingAs($this->user, 'user')
            ->postJson('/api/v1/tables', $this->payload($this->floor->id))
            ->assertStatus(422)
            ->assertJsonValidationErrors('number')
            ->assertJsonPath('errors.number.0', 'A table with this number already exists on this floor.');

        $this->actingAs($this->user, 'user')
            ->putJson("/api/v1/tables/{$second}", $this->payload($this->floor->id))
            ->assertStatus(422)
            ->assertJsonValidationErrors('number');

        $this->actingAs($this->user, 'user')
            ->putJson("/api/v1/tables/{$first}", $this->payload($this->floor->id))
            ->assertOk();

        $this->actingAs($this->user, 'user')
            ->postJson('/api/v1/tables', $this->payload($this->otherFloor->id))
            ->assertCreated();
    }
}
