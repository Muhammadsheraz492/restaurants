<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Invoice;
use App\Models\KitchenTicket;
use App\Models\MenuItem;
use App\Models\MenuItemVariant;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\RegisterSession;
use App\Models\Station;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A bill is charged once, however many times Pay reaches the server — a
 * double tap, a retried request, or the offline queue replaying it.
 *
 * Truly parallel requests can't be raced inside one PHPUnit process; the row
 * lock in CheckoutService covers those. What is checked here is the outcome
 * any second request must have: replayed when it carries the same key,
 * refused when it doesn't.
 */
class CheckoutDoublePayTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $user;

    protected PaymentMethod $cash;

    protected Order $order;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Double Pay Restaurant',
            'slug' => 'double-pay',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@double-pay.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);

        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
        $branch = Branch::where('tenant_id', $this->tenant->id)->firstOrFail();

        RegisterSession::create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $branch->id,
            'cashier_id' => $this->user->id,
            'opened_by' => $this->user->id,
            'business_date' => now()->toDateString(),
            'status' => RegisterSession::STATUS_OPEN,
            'opening_float' => 0,
            'opened_at' => now(),
        ]);

        $this->cash = PaymentMethod::where('code', 'cash')->first()
            ?? PaymentMethod::create(['tenant_id' => $this->tenant->id, 'name' => 'Cash', 'code' => 'cash', 'is_active' => true]);

        $item = MenuItem::create(['tenant_id' => $this->tenant->id, 'name' => 'Burger', 'is_active' => true, 'is_available' => true]);
        Station::firstOrCreate(
            [
                'tenant_id' => $this->tenant->id,
                'branch_id' => $branch->id,
                'name' => 'Kitchen',
            ],
            [
                'code' => 'KITCHEN',
                'is_active' => true,
                'is_default' => true,
            ],
        );
        $variant = MenuItemVariant::create([
            'tenant_id' => $this->tenant->id, 'menu_item_id' => $item->id, 'name' => 'Regular',
            'price' => 50000, 'is_default' => true, 'is_active' => true,
        ]);

        $id = $this->actingAs($this->user, 'user')
            ->postJson('/api/v1/orders', ['order_type' => 'takeaway'])
            ->assertCreated()
            ->json('data.id');

        $this->actingAs($this->user, 'user')
            ->putJson("/api/v1/orders/{$id}", ['items' => [['variant_id' => $variant->id, 'quantity' => 1]]])
            ->assertOk();

        $this->order = Order::findOrFail($id);
    }

    protected function pay(array $headers = [])
    {
        return $this->actingAs($this->user, 'user')->postJson(
            "/api/v1/orders/{$this->order->id}/pay",
            ['payments' => [['payment_method_id' => $this->cash->id, 'amount' => (int) $this->order->total]], 'print' => false],
            $headers,
        );
    }

    protected function assertChargedOnce(): void
    {
        $this->assertSame(1, Payment::where('order_id', $this->order->id)->count());
        $this->assertSame(1, Invoice::where('order_id', $this->order->id)->count());
        $this->assertSame(Order::STATUS_COMPLETED, $this->order->fresh()->status);
    }

    public function test_a_second_pay_on_a_paid_order_is_refused(): void
    {
        $this->pay()->assertOk();

        $this->pay()
            ->assertStatus(422)
            ->assertJsonPath('errors.order.0', 'This order is not open.');

        $this->assertChargedOnce();
    }

    public function test_a_directly_charged_order_still_waits_for_dispatch(): void
    {
        $this->order->forceFill(['order_type' => Order::TYPE_DINE_IN])->save();

        $this->pay()->assertOk();

        $this->assertNull($this->order->fresh()->handed_over_at);
    }

    public function test_a_discount_bigger_than_the_bill_is_refused_not_capped(): void
    {
        $discount = fn (string $type, int $value) => $this->actingAs($this->user, 'user')
            ->postJson("/api/v1/orders/{$this->order->id}/discount", ['type' => $type, 'value' => $value]);

        // Rs 5,000 off a Rs 500 bill, and 150% off: both refused.
        $discount('amount', 500_000)->assertStatus(422)->assertJsonValidationErrors('value');
        $discount('percent', 150)->assertStatus(422)->assertJsonValidationErrors('value');

        $order = $this->order->fresh();
        $this->assertSame(0, (int) $order->discount_total);
        $this->assertSame(50000, (int) $order->total);
        // A refused discount is not recorded as given.
        $this->assertSame(0, \App\Models\Approval::where('action', \App\Models\Approval::ACTION_DISCOUNT)->count());

        // A sensible one still works.
        $discount('amount', 10_000)->assertOk();
        $this->assertSame(10_000, (int) $this->order->fresh()->discount_total);
    }

    public function test_a_rejected_payment_does_not_send_the_order_to_the_kitchen(): void
    {
        // Rs 1 against a Rs 500 bill: refused, so nothing may happen at all.
        $this->actingAs($this->user, 'user')->postJson("/api/v1/orders/{$this->order->id}/pay", [
            'payments' => [['payment_method_id' => $this->cash->id, 'amount' => 100]],
            'kitchen_dispatch' => 'both',
            'print' => false,
        ])->assertStatus(422);

        $this->assertSame(0, KitchenTicket::where('order_id', $this->order->id)->count());
        $this->assertNull($this->order->items()->first()->fired_at);
        $this->assertSame(Order::STATUS_OPEN, $this->order->fresh()->status);
    }

    public function test_a_completed_sale_can_be_voided_and_its_money_and_books_reversed(): void
    {
        $this->pay()->assertOk();

        $this->actingAs($this->user, 'user')
            ->postJson("/api/v1/orders/{$this->order->id}/void", ['reason' => 'customer changed mind'])
            ->assertOk();

        $this->assertSame(Order::STATUS_VOIDED, $this->order->fresh()->status);
        // The cash is handed back and the sale's journal entry is reversed.
        $this->assertSame(1, \App\Models\PaymentRefund::where('order_id', $this->order->id)->count());
        $this->assertSame(1, \App\Models\JournalEntry::whereNotNull('reversal_of')
            ->where('source_type', $this->order->getMorphClass())->where('source_id', $this->order->id)
            ->distinct('reference')->count('reference'));
    }

    public function test_a_refused_void_is_not_recorded_as_a_void(): void
    {
        $void = fn () => $this->actingAs($this->user, 'user')
            ->postJson("/api/v1/orders/{$this->order->id}/void", ['reason' => 'wrong order']);

        $void()->assertOk();
        // Already voided: refused, and the Voids report must still say 1.
        $void()->assertStatus(422);

        $this->assertSame(1, \App\Models\Approval::where('action', \App\Models\Approval::ACTION_VOID_ORDER)->count());
    }

    public function test_an_open_order_already_in_the_kitchen_can_be_voided_and_its_ticket_is_pulled(): void
    {
        // Sent to the kitchen but not paid - the POS Live tab voids it.
        $this->actingAs($this->user, 'user')
            ->postJson("/api/v1/orders/{$this->order->id}/confirm", ['dispatch' => 'board'])->assertOk();
        $ticket = KitchenTicket::where('order_id', $this->order->id)->sole();
        $this->assertSame(Order::STATUS_OPEN, $this->order->fresh()->status);

        $this->actingAs($this->user, 'user')
            ->postJson("/api/v1/orders/{$this->order->id}/void", ['reason' => 'guest walked out'])
            ->assertOk();

        $this->assertSame(Order::STATUS_VOIDED, $this->order->fresh()->status);
        $this->assertSame(KitchenTicket::STATUS_CANCELLED, $ticket->fresh()->status);
        $this->assertSame(0, Payment::where('order_id', $this->order->id)->count());
    }

    public function test_a_paid_order_stays_on_the_kitchen_board_until_the_cook_bumps_it(): void
    {
        // Counter service pays first: payment and cooking are independent, so
        // the ticket must reach the kitchen and stay there until it is bumped.
        $this->pay()->assertOk();

        $ticket = KitchenTicket::where('order_id', $this->order->id)->sole();
        $this->assertSame(KitchenTicket::STATUS_NEW, $ticket->status);

        $board = $this->actingAs($this->user, 'user')->getJson('/api/v1/kitchen/board')->assertOk();
        $this->assertContains($ticket->id, collect($board->json('data.tickets'))->pluck('id')->all());
    }

    public function test_a_repeated_pay_with_the_same_key_is_replayed_not_charged_again(): void
    {
        $key = ['Idempotency-Key' => 'pay-attempt-1'];

        $first = $this->pay($key)->assertOk();

        $this->pay($key)
            ->assertOk()
            ->assertHeader('Idempotent-Replayed', 'true')
            ->assertJsonPath('data.id', $first->json('data.id'));

        $this->assertChargedOnce();
    }
}
