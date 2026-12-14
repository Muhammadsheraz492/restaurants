<?php

namespace Tests\Feature;

use App\Models\DiningTable;
use App\Models\Floor;
use App\Models\Station;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * KDS-002, TBL-001, TBL-002: names that pickers show must be unique, and a
 * new table must land somewhere it can be seen and tapped.
 */
class FloorAndStationTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Floor Restaurant',
            'slug' => 'floor-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@floor.test',
            'admin_password' => 'password',
        ]);
        app(TenantContext::class)->set($this->tenant->id);
        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
    }

    public function test_a_station_name_or_code_already_in_use_is_refused(): void
    {
        $this->actingAs($this->user, 'user')
            ->postJson('/api/v1/kitchen/stations', ['name' => 'Grill', 'code' => 'grill'])
            ->assertCreated();

        // QA's case: the same name and code again.
        $this->actingAs($this->user, 'user')
            ->postJson('/api/v1/kitchen/stations', ['name' => 'Grill', 'code' => 'grill'])
            ->assertStatus(422)->assertJsonValidationErrors(['name', 'code']);

        // Different case is still the same station.
        $this->actingAs($this->user, 'user')
            ->postJson('/api/v1/kitchen/stations', ['name' => 'GRILL', 'code' => 'other'])
            ->assertStatus(422)->assertJsonValidationErrors('name');

        $this->assertSame(1, Station::where('name', 'Grill')->count());
    }

    public function test_a_station_can_be_saved_again_under_its_own_name(): void
    {
        $id = $this->actingAs($this->user, 'user')
            ->postJson('/api/v1/kitchen/stations', ['name' => 'Grill', 'code' => 'grill'])
            ->assertCreated()->json('data.id');

        $this->actingAs($this->user, 'user')
            ->putJson("/api/v1/kitchen/stations/{$id}", ['name' => 'Grill', 'code' => 'grill', 'color' => '#FF0000'])
            ->assertOk();
    }

    public function test_a_floor_name_already_in_use_is_refused_in_any_case(): void
    {
        $this->actingAs($this->user, 'user')
            ->postJson('/api/v1/tables/floors', ['name' => 'Ground Floor'])->assertCreated();

        foreach (['Ground Floor', 'ground floor'] as $name) {
            $this->actingAs($this->user, 'user')
                ->postJson('/api/v1/tables/floors', ['name' => $name])
                ->assertStatus(422)->assertJsonValidationErrors('name');
        }

        $this->assertSame(1, Floor::count());
    }

    public function test_new_tables_are_placed_apart_instead_of_on_top_of_each_other(): void
    {
        $floor = $this->actingAs($this->user, 'user')
            ->postJson('/api/v1/tables/floors', ['name' => 'Ground Floor'])->json('data.id');

        foreach (['T1', 'T2', 'T3', 'T4'] as $number) {
            $this->actingAs($this->user, 'user')
                ->postJson('/api/v1/tables', ['floor_id' => $floor, 'number' => $number, 'seats' => 4])
                ->assertCreated();
        }

        $spots = DiningTable::where('floor_id', $floor)->get()
            ->map(fn (DiningTable $t) => ((float) $t->x).','.((float) $t->y));

        // Four tables, four different places.
        $this->assertCount(4, $spots->unique());
    }
}
