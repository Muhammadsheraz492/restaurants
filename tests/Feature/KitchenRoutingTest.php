<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\KitchenTicket;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Station;
use App\Models\Tenant;
use App\Models\User;
use App\Services\KitchenTicketService;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Where a fired line lands.
 *
 * A line goes to exactly ONE station. Mapped to one it goes there; mapped to
 * none, or to SEVERAL, it goes to the default station — two screens showing the
 * same burger meant two cooks starting it and one of them wasting the work.
 */
class KitchenRoutingTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Routing Test Restaurant',
            'slug' => 'routing-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@routing.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);

        // Firing broadcasts each ticket to its station's channel; there is no
        // Reverb server in a test run, and none is needed to see where a line
        // landed.
        config(['broadcasting.default' => 'null']);

        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
    }

    /** Kitchen is the seeded default; Bar is the other seeded station. */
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

    protected function routeTo(MenuItem $item, Station ...$stations): void
    {
        $item->stations()->sync(
            collect($stations)->mapWithKeys(fn (Station $s) => [$s->id => ['tenant_id' => $this->tenant->id]])->all()
        );
    }

    /** An open order with one line for the given item. */
    protected function orderFor(MenuItem $item): Order
    {
        $order = Order::create([
            'tenant_id' => $this->tenant->id,
            'order_number' => 1001,
            'order_type' => 'dine_in',
            'status' => 'open',
        ]);

        OrderItem::create([
            'tenant_id' => $this->tenant->id,
            'order_id' => $order->id,
            'menu_item_id' => $item->id,
            'name' => $item->name,
            'quantity' => 1,
        ]);

        return $order->fresh();
    }

    protected function fire(Order $order)
    {
        return app(KitchenTicketService::class)->fire($order, $this->user->id);
    }

    public function test_a_line_routed_to_one_station_fires_there(): void
    {
        $burger = $this->menuItem('Beef Burger');
        $this->routeTo($burger, $this->station('bar'));

        $this->fire($this->orderFor($burger));

        $ticket = KitchenTicket::sole();
        $this->assertSame($this->station('bar')->id, $ticket->station_id);
    }

    public function test_a_line_routed_to_two_stations_fires_only_to_the_default(): void
    {
        $burger = $this->menuItem('Beef Burger');
        $this->routeTo($burger, $this->station('kitchen'), $this->station('bar'));

        $this->fire($this->orderFor($burger));

        // One ticket, not one per station — and it is the default's.
        $this->assertSame(1, KitchenTicket::count());
        $this->assertSame($this->station('kitchen')->id, KitchenTicket::sole()->station_id);
    }

    public function test_an_ambiguous_line_goes_to_the_default_even_when_the_default_is_not_one_of_them(): void
    {
        $grill = Station::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Grill',
            'code' => 'GRILL',
            'is_active' => true,
        ]);
        $burger = $this->menuItem('Beef Burger');
        $this->routeTo($burger, $this->station('bar'), $grill);

        $this->fire($this->orderFor($burger));

        $this->assertSame($this->station('kitchen')->id, KitchenTicket::sole()->station_id);
    }

    public function test_a_line_routed_nowhere_falls_back_to_the_default(): void
    {
        $this->fire($this->orderFor($this->menuItem('Beef Burger')));

        $this->assertSame($this->station('kitchen')->id, KitchenTicket::sole()->station_id);
    }

    public function test_two_items_at_two_stations_still_fire_one_ticket_each(): void
    {
        $burger = $this->menuItem('Beef Burger');
        $lemonade = $this->menuItem('Lemonade');
        $this->routeTo($burger, $this->station('kitchen'));
        $this->routeTo($lemonade, $this->station('bar'));

        $order = Order::create([
            'tenant_id' => $this->tenant->id,
            'order_number' => 1002,
            'order_type' => 'dine_in',
            'status' => 'open',
        ]);
        foreach ([$burger, $lemonade] as $item) {
            OrderItem::create([
                'tenant_id' => $this->tenant->id,
                'order_id' => $order->id,
                'menu_item_id' => $item->id,
                'name' => $item->name,
                'quantity' => 1,
            ]);
        }

        $this->fire($order->fresh());

        $this->assertSame(2, KitchenTicket::count());
        $this->assertEqualsCanonicalizing(
            [$this->station('kitchen')->id, $this->station('bar')->id],
            KitchenTicket::pluck('station_id')->all(),
        );
    }

    public function test_repeated_fire_returns_existing_tickets_without_creating_another_round(): void
    {
        $burger = $this->menuItem('Beef Burger');
        $this->routeTo($burger, $this->station('kitchen'));
        $order = $this->orderFor($burger);

        $first = $this->fire($order);
        $second = $this->fire($order->fresh());

        $this->assertCount(1, $first);
        $this->assertCount(1, $second);
        $this->assertSame(1, KitchenTicket::where('order_id', $order->id)->count());
        $this->assertSame(1, KitchenTicket::where('order_id', $order->id)->value('round'));
        $this->assertNotNull($order->fresh()->items()->first()->fired_at);
    }
}
