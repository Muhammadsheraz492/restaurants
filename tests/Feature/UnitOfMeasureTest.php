<?php

namespace Tests\Feature;

use App\Models\InventoryItem;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use App\Services\TenantProvisioningService;
use App\Services\UnitConverter;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Units of measure.
 *
 * A unit is a BASE — the smallest thing its dimension is counted in — or is
 * built FROM a base and carries on its own row how many of it one of itself is
 * worth. One row, one truth: the same pair cannot be given two factors, a
 * kilogram cannot be defined against a litre, and there is no chain of
 * conversions for anyone to follow.
 */
class UnitOfMeasureTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Unit Test Restaurant',
            'slug' => 'unit-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@unit.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);

        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
    }

    protected function unit(string $code): Unit
    {
        return Unit::where('code', $code)->firstOrFail();
    }

    public function test_provisioning_seeds_one_base_per_dimension_with_units_built_on_it(): void
    {
        $this->assertTrue($this->unit('g')->isBase());
        $this->assertTrue($this->unit('ml')->isBase());
        $this->assertTrue($this->unit('pc')->isBase());

        $kg = $this->unit('kg');
        $this->assertFalse($kg->isBase());
        $this->assertSame($this->unit('g')->id, $kg->base_unit_id);
        $this->assertSame(1000.0, $kg->factor());
        $this->assertSame('1 kg = 1000 g', $kg->conversionLabel());

        // A unit measures whatever its base measures.
        $this->assertSame(Unit::DIMENSION_WEIGHT, $kg->dimension);
    }

    public function test_conversion_runs_through_the_shared_base_in_both_directions(): void
    {
        $converter = app(UnitConverter::class);
        $g = $this->unit('g');
        $kg = $this->unit('kg');
        $bag = $this->unit('bag');

        $this->assertSame(2000.0, $converter->toBase(2, $kg->id, $g->id));
        // The old converter could only go one way per recorded pair.
        $this->assertSame(3.0, $converter->toBase(3000, $g->id, $kg->id));
        // And two derived units convert between themselves: 20,000g / 1,000g.
        $this->assertSame(20.0, $converter->toBase(1, $bag->id, $kg->id));
        $this->assertSame(5.0, $converter->toBase(5, $kg->id, $kg->id));
    }

    public function test_units_that_do_not_share_a_base_cannot_be_converted(): void
    {
        // A kilogram is not a number of litres, and pretending otherwise is how
        // a recipe silently costs ten times what it should.
        $this->expectException(InvalidArgumentException::class);

        app(UnitConverter::class)->toBase(1, $this->unit('kg')->id, $this->unit('l')->id);
    }

    public function test_a_base_unit_is_created_owing_nothing_to_anything(): void
    {
        // One base per dimension (CAT-004): clear the seeded Count family so
        // Count has no base, then make a new one.
        Unit::whereIn('code', ['dozen', 'crate'])->delete();
        $this->unit('pc')->delete();

        $response = $this->actingAs($this->user, 'user')->postJson('/api/v1/catalogue/units', [
            'name' => 'Each',
            'code' => 'ea',
            'is_base' => true,
            'dimension' => Unit::DIMENSION_COUNT,
        ])->assertStatus(201);

        $this->assertTrue($response->json('data.is_base'));
        $this->assertNull($response->json('data.base_unit_id'));
        // JSON renders a whole number without its decimal, so compare loosely.
        $this->assertEquals(1, $response->json('data.conversion_factor'));
    }

    public function test_a_derived_unit_must_name_a_base_and_a_factor(): void
    {
        $this->actingAs($this->user, 'user')->postJson('/api/v1/catalogue/units', [
            'name' => 'Sack', 'code' => 'sack', 'is_base' => false, 'conversion_factor' => 50,
        ])->assertStatus(422);

        $this->actingAs($this->user, 'user')->postJson('/api/v1/catalogue/units', [
            'name' => 'Sack', 'code' => 'sack', 'is_base' => false, 'base_unit_id' => $this->unit('g')->id,
        ])->assertStatus(422);

        $this->assertSame(0, Unit::where('code', 'sack')->count());
    }

    public function test_a_unit_cannot_be_built_on_another_derived_unit(): void
    {
        // Chains are what let two units disagree about how big the same thing
        // is, so a base is the only thing that can be built on.
        $this->actingAs($this->user, 'user')->postJson('/api/v1/catalogue/units', [
            'name' => 'Pallet',
            'code' => 'pallet',
            'is_base' => false,
            'base_unit_id' => $this->unit('kg')->id,
            'conversion_factor' => 500,
        ])->assertStatus(422);
    }

    public function test_a_derived_unit_takes_its_dimension_from_its_base(): void
    {
        $this->actingAs($this->user, 'user')->postJson('/api/v1/catalogue/units', [
            'name' => 'Sack',
            'code' => 'sack',
            'is_base' => false,
            'base_unit_id' => $this->unit('g')->id,
            'conversion_factor' => 50000,
            // Claiming otherwise must not stick.
            'dimension' => Unit::DIMENSION_VOLUME,
        ])->assertStatus(201);

        $this->assertSame(Unit::DIMENSION_WEIGHT, $this->unit('sack')->dimension);
    }

    public function test_a_base_with_units_built_on_it_cannot_stop_being_one(): void
    {
        $this->actingAs($this->user, 'user')->putJson('/api/v1/catalogue/units/'.$this->unit('g')->id, [
            'is_base' => false,
            'base_unit_id' => $this->unit('pc')->id,
            'conversion_factor' => 5,
        ])->assertStatus(422);

        $this->assertTrue($this->unit('g')->fresh()->isBase());
    }

    public function test_a_unit_in_use_cannot_be_deleted(): void
    {
        InventoryItem::create([
            'name' => 'Flour',
            'base_unit_id' => $this->unit('kg')->id,
            'cost_per_base_unit' => 10000,
            'on_hand_base' => 0,
            'is_active' => true,
        ]);

        $this->actingAs($this->user, 'user')
            ->deleteJson('/api/v1/catalogue/units/'.$this->unit('kg')->id)
            ->assertStatus(422);

        // Nor can a base be deleted out from under the units built on it.
        $this->actingAs($this->user, 'user')
            ->deleteJson('/api/v1/catalogue/units/'.$this->unit('g')->id)
            ->assertStatus(422);

        $this->assertNotNull($this->unit('kg'));
    }

    public function test_the_list_reports_its_kpis_and_only_offers_bases_to_build_on(): void
    {
        $body = $this->actingAs($this->user, 'user')
            ->getJson('/api/v1/catalogue/units')
            ->assertOk()
            ->json();

        $this->assertSame(8, $body['meta']['kpis']['total']);
        $this->assertSame(3, $body['meta']['kpis']['base']);
        $this->assertSame(5, $body['meta']['kpis']['derived']);

        $offered = collect($body['meta']['base_units'])->pluck('code')->sort()->values()->all();
        $this->assertSame(['g', 'ml', 'pc'], $offered);

        // A base knows what has been built on it.
        $gram = collect($body['data'])->firstWhere('code', 'g');
        $this->assertSame(2, $gram['derived_units_count']);
    }

    public function test_the_list_can_be_filtered(): void
    {
        $weights = $this->actingAs($this->user, 'user')
            ->getJson('/api/v1/catalogue/units?dimension='.Unit::DIMENSION_WEIGHT)
            ->assertOk()
            ->json('data');

        // The base sorts above the units built on it, then by name.
        $this->assertSame(['g', 'bag', 'kg'], collect($weights)->pluck('code')->values()->all());

        $bases = $this->actingAs($this->user, 'user')
            ->getJson('/api/v1/catalogue/units?kind=base')
            ->assertOk()
            ->json('data');

        $this->assertTrue(collect($bases)->every(fn ($u) => $u['is_base']));
    }
}
