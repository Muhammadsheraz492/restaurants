<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\KitchenTicket;
use App\Models\MenuItem;
use App\Models\Station;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Kitchen stations — the screens a ticket can land on.
 *
 * A new tenant starts with two: Kitchen (the default) and Bar.
 *
 * An item routed nowhere falls back to the DEFAULT station; with no default at
 * all it reaches no screen and the kitchen never sees the order, so the list
 * reports both numbers. And a station that has worked tickets cannot be
 * deleted: kitchen_tickets cascades, so deleting it would erase the prep times
 * the reports are built from.
 */
class KitchenStationTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Station Test Restaurant',
            'slug' => 'station-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@station.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);

        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
    }

    /** One of the two stations every tenant is provisioned with. */
    protected function station(string $code): Station
    {
        return Station::where('code', $code)->firstOrFail();
    }

    protected function menuItem(string $name): MenuItem
    {
        $category = Category::firstOrCreate(['name' => 'Mains'], ['sort_order' => 0, 'is_active' => true]);

        return MenuItem::create([
            'tenant_id' => $this->tenant->id,
            'category_id' => $category->id,
            'name' => $name,
            'is_active' => true,
            'is_available' => true,
        ]);
    }

    protected function routeTo(Station $station, MenuItem ...$items): void
    {
        $station->menuItems()->sync(
            collect($items)->mapWithKeys(fn (MenuItem $i) => [$i->id => ['tenant_id' => $this->tenant->id]])->all()
        );
    }

    protected function index(string $query = ''): array
    {
        return $this->actingAs($this->user, 'user')
            ->getJson('/api/v1/kitchen/stations'.($query ? "?{$query}" : ''))
            ->assertOk()
            ->json();
    }

    protected function row(array $body, string $name): array
    {
        return collect($body['data'])->firstWhere('name', $name);
    }

    public function test_the_list_counts_what_is_routed_and_what_is_not(): void
    {
        $this->routeTo($this->station('kitchen'), $this->menuItem('Margherita Pizza'));
        $this->menuItem('Chicken Karahi');

        $kpis = $this->index()['meta']['kpis'];

        $this->assertSame(2, $kpis['total']);
        $this->assertSame(2, $kpis['active']);
        $this->assertSame(1, $kpis['routed_items']);
        $this->assertSame(1, $kpis['unrouted_items']);
        $this->assertSame('Kitchen', $kpis['default_station']);
    }

    public function test_the_list_says_when_nothing_is_the_default(): void
    {
        // Without one, an unrouted item reaches no screen at all.
        $this->station('kitchen')->update(['is_default' => false]);

        $this->assertNull($this->index()['meta']['kpis']['default_station']);
    }

    public function test_the_list_filters_by_search_and_status(): void
    {
        $this->station('bar')->update(['is_active' => false]);

        $this->assertSame(['Bar'], array_column($this->index('q=bar')['data'], 'name'));
        $this->assertSame(['Kitchen'], array_column($this->index('is_active=1')['data'], 'name'));
        $this->assertSame(['Bar'], array_column($this->index('is_active=0')['data'], 'name'));

        // The KPIs are counted over every station, not the filtered list.
        $this->assertSame(2, $this->index('is_active=1')['meta']['kpis']['total']);
        $this->assertSame(1, $this->index('is_active=1')['meta']['kpis']['active']);
    }

    public function test_only_one_station_can_be_the_default(): void
    {
        $this->actingAs($this->user, 'user')
            ->postJson('/api/v1/kitchen/stations', ['name' => 'Grill', 'is_default' => true])
            ->assertStatus(201);

        $this->assertFalse($this->station('kitchen')->fresh()->is_default);
        $this->assertSame('Grill', Station::where('is_default', true)->sole()->name);
    }

    public function test_a_new_station_gets_a_code_from_its_name(): void
    {
        $this->actingAs($this->user, 'user')
            ->postJson('/api/v1/kitchen/stations', ['name' => 'Hot kitchen'])
            ->assertStatus(201)
            ->assertJsonPath('data.code', 'HOT-KITCHEN');
    }

    public function test_a_generated_code_never_collides_and_a_typed_one_is_kept(): void
    {
        $this->actingAs($this->user, 'user')->postJson('/api/v1/kitchen/stations', ['name' => 'Grill'])->assertStatus(201);
        // A different name (names are unique) that makes the same code.
        $this->actingAs($this->user, 'user')
            ->postJson('/api/v1/kitchen/stations', ['name' => 'Grill!'])
            ->assertStatus(201)
            ->assertJsonPath('data.code', 'GRILL-2');

        $this->actingAs($this->user, 'user')
            ->postJson('/api/v1/kitchen/stations', ['name' => 'Pass', 'code' => 'PS'])
            ->assertStatus(201)
            ->assertJsonPath('data.code', 'PS');
    }

    public function test_a_station_shows_what_routes_to_it_and_what_it_has_worked(): void
    {
        $kitchen = $this->station('kitchen');
        $pizza = $this->menuItem('Margherita Pizza');
        $burger = $this->menuItem('Beef Burger');
        $this->routeTo($kitchen, $pizza, $burger);
        // The burger is also on the bar's map, so it fires to the default one.
        $burger->stations()->attach($this->station('bar')->id, ['tenant_id' => $this->tenant->id]);

        KitchenTicket::create([
            'tenant_id' => $this->tenant->id,
            'station_id' => $kitchen->id,
            'order_number' => 21,
            'status' => 'new',
        ]);

        $data = $this->actingAs($this->user, 'user')
            ->getJson("/api/v1/kitchen/stations/{$kitchen->id}")
            ->assertOk()
            ->json('data');

        $this->assertSame(2, $data['kpis']['items_routed']);
        $this->assertSame(1, $data['kpis']['ambiguous_items']);
        $this->assertSame(1, $data['kpis']['open_now']);
        $this->assertSame(1, $data['kpis']['tickets_total']);
        // Nothing has been bumped, so there is no prep time to average.
        $this->assertNull($data['kpis']['recent_avg_seconds']);

        $items = collect($data['menu_items'])->keyBy('name');
        $this->assertSame(['Bar'], $items['Beef Burger']['other_stations']);
        $this->assertSame([], $items['Margherita Pizza']['other_stations']);
        $this->assertCount(1, $data['recent_tickets']);
    }

    public function test_a_station_that_has_worked_tickets_cannot_be_deleted(): void
    {
        $bar = $this->station('bar');
        KitchenTicket::create([
            'tenant_id' => $this->tenant->id,
            'station_id' => $bar->id,
            'order_number' => 12,
            'status' => 'bumped',
        ]);

        $this->actingAs($this->user, 'user')
            ->deleteJson("/api/v1/kitchen/stations/{$bar->id}")
            ->assertStatus(422);

        // Both the station and the ticket it worked are still there.
        $this->assertNotNull($bar->fresh());
        $this->assertSame(1, KitchenTicket::count());
    }

    public function test_a_station_that_has_worked_nothing_is_deleted_with_its_routing(): void
    {
        $bar = $this->station('bar');
        $item = $this->menuItem('Lemonade');
        $this->routeTo($bar, $item);

        $this->actingAs($this->user, 'user')
            ->deleteJson("/api/v1/kitchen/stations/{$bar->id}")
            ->assertOk();

        $this->assertNull($bar->fresh());
        // The item itself survives — only the routing went with the station.
        $this->assertNotNull($item->fresh());
    }

    public function test_a_stations_routing_map_is_replaced_wholesale(): void
    {
        $bar = $this->station('bar');
        $pizza = $this->menuItem('Margherita Pizza');
        $lemonade = $this->menuItem('Lemonade');

        $this->actingAs($this->user, 'user')
            ->putJson("/api/v1/kitchen/stations/{$bar->id}/menu-items", ['menu_item_ids' => [$pizza->id, $lemonade->id]])
            ->assertOk();

        $this->actingAs($this->user, 'user')
            ->putJson("/api/v1/kitchen/stations/{$bar->id}/menu-items", ['menu_item_ids' => [$lemonade->id]])
            ->assertOk()
            ->assertJsonPath('data.menu_item_ids', [$lemonade->id]);

        $this->assertSame(1, $this->row($this->index(), 'Bar')['menu_items_count']);
    }

    public function test_a_station_reports_how_many_tickets_it_has_worked(): void
    {
        $kitchen = $this->station('kitchen');
        foreach ([11, 12] as $number) {
            KitchenTicket::create([
                'tenant_id' => $this->tenant->id,
                'station_id' => $kitchen->id,
                'order_number' => $number,
                'status' => 'bumped',
            ]);
        }

        $body = $this->index();

        $this->assertSame(2, $this->row($body, 'Kitchen')['tickets_count']);
        $this->assertSame(0, $this->row($body, 'Bar')['tickets_count']);
    }
}
