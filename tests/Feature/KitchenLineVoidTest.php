<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\KitchenTicket;
use App\Models\KitchenTicketItem;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Services\KitchenTicketService;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A line voided at the till after it was sent must come off the kitchen's
 * ticket, or the station goes on making food nobody will pay for.
 */
class KitchenLineVoidTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Order $order;

    protected OrderItem $keep;

    protected OrderItem $void;

    protected function setUp(): void
    {
        parent::setUp();

        $tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Line Void Restaurant',
            'slug' => 'line-void',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@line-void.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($tenant->id);
        config(['broadcasting.default' => 'null']);

        $this->user = User::where('tenant_id', $tenant->id)->firstOrFail();

        $category = Category::firstOrCreate(['name' => 'Mains'], ['sort_order' => 0, 'is_active' => true]);
        $burger = MenuItem::create(['tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'Burger', 'is_active' => true, 'is_available' => true]);
        $fries = MenuItem::create(['tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'Fries', 'is_active' => true, 'is_available' => true]);

        $this->order = Order::create(['tenant_id' => $tenant->id, 'order_number' => 1001, 'order_type' => 'takeaway', 'status' => 'open']);
        $this->keep = OrderItem::create(['tenant_id' => $tenant->id, 'order_id' => $this->order->id, 'menu_item_id' => $burger->id, 'name' => 'Burger', 'quantity' => 1]);
        $this->void = OrderItem::create(['tenant_id' => $tenant->id, 'order_id' => $this->order->id, 'menu_item_id' => $fries->id, 'name' => 'Fries', 'quantity' => 2]);

        // Both lines go to the default station, on one ticket.
        app(KitchenTicketService::class)->fire($this->order->fresh(), $this->user->id);
    }

    protected function kitchen(): KitchenTicketService
    {
        return app(KitchenTicketService::class);
    }

    protected function lineFor(OrderItem $item): KitchenTicketItem
    {
        return KitchenTicketItem::where('order_item_id', $item->id)->sole();
    }

    public function test_the_voided_line_is_marked_and_the_rest_of_the_ticket_carries_on(): void
    {
        $this->kitchen()->voidLine($this->void, $this->user->id);

        $this->assertSame(KitchenTicketItem::STATUS_VOIDED, $this->lineFor($this->void)->status);
        $this->assertSame(KitchenTicketItem::STATUS_NEW, $this->lineFor($this->keep)->status);
        $this->assertSame(KitchenTicket::STATUS_NEW, KitchenTicket::sole()->status);
    }

    public function test_starting_bumping_and_recalling_never_bring_a_voided_line_back(): void
    {
        $this->kitchen()->voidLine($this->void, $this->user->id);
        $ticket = KitchenTicket::sole();

        $this->kitchen()->start($ticket, $this->user->id);
        $this->assertSame(KitchenTicketItem::STATUS_VOIDED, $this->lineFor($this->void)->status);
        $this->assertSame(KitchenTicketItem::STATUS_PREPARING, $this->lineFor($this->keep)->status);

        $this->kitchen()->bump($ticket->fresh(), $this->user->id);
        $this->assertSame(KitchenTicketItem::STATUS_VOIDED, $this->lineFor($this->void)->status);

        $this->kitchen()->recall($ticket->fresh(), $this->user->id);
        $this->assertSame(KitchenTicketItem::STATUS_VOIDED, $this->lineFor($this->void)->status);
    }

    public function test_a_ticket_with_every_line_voided_is_cancelled(): void
    {
        $this->kitchen()->voidLine($this->void, $this->user->id);
        $this->kitchen()->voidLine($this->keep, $this->user->id);

        $this->assertSame(KitchenTicket::STATUS_CANCELLED, KitchenTicket::sole()->status);
    }

    public function test_a_bumped_ticket_is_left_alone(): void
    {
        $this->kitchen()->bump(KitchenTicket::sole(), $this->user->id);

        $this->kitchen()->voidLine($this->void, $this->user->id);

        $this->assertSame(KitchenTicketItem::STATUS_BUMPED, $this->lineFor($this->void)->status);
    }

    public function test_a_paid_order_stays_on_the_board_and_a_voided_one_leaves_it(): void
    {
        $boardIds = fn () => collect(
            $this->actingAs($this->user, 'user')->getJson('/api/v1/kitchen/board')->assertOk()->json('data.tickets')
        )->pluck('id')->all();

        // Paying does not cook the food: the ticket waits for the cook's bump.
        $this->order->update(['status' => Order::STATUS_COMPLETED]);
        $this->assertContains(KitchenTicket::sole()->id, $boardIds());

        $this->order->update(['status' => Order::STATUS_VOIDED]);
        $this->assertNotContains(KitchenTicket::sole()->id, $boardIds());
    }
}
