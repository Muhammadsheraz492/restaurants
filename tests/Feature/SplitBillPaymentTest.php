<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Invoice;
use App\Models\MenuItem;
use App\Models\MenuItemVariant;
use App\Models\Order;
use App\Models\OrderSplit;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\RegisterSession;
use App\Models\Tax;
use App\Models\Tenant;
use App\Models\User;
use App\Services\RegisterSessionService;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A split bill is still one sale. Each guest's share is paid with a real
 * payment, the shares add up to the WHOLE bill (tax included), and the sale is
 * booked once — with every share's tender — when the last share is paid.
 *
 * The bill used throughout: 2 x Burger (Rs 1,000, 16% on top) + 1 x Juice
 * (Rs 500, no tax) = Rs 2,500 + Rs 320 tax = Rs 2,820.
 */
class SplitBillPaymentTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $user;

    protected RegisterSession $session;

    protected PaymentMethod $cash;

    protected PaymentMethod $card;

    protected Order $order;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Split Bill Restaurant',
            'slug' => 'split-bill',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@split-bill.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);

        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
        $branch = Branch::where('tenant_id', $this->tenant->id)->firstOrFail();

        $this->session = RegisterSession::create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $branch->id,
            'cashier_id' => $this->user->id,
            'opened_by' => $this->user->id,
            'business_date' => now()->toDateString(),
            'status' => RegisterSession::STATUS_OPEN,
            'opening_float' => 0,
            'opened_at' => now(),
        ]);

        $this->cash = $this->method('cash', 'Cash', true);
        $this->card = $this->method('card', 'Card', false);

        $gst = Tax::create(['tenant_id' => $this->tenant->id, 'name' => 'GST 16%', 'rate' => 16, 'is_inclusive' => false, 'is_active' => true]);

        $burger = $this->variant('Burger', 100000, $gst->id);
        $juice = $this->variant('Juice', 50000, null);

        $id = $this->api('POST', '/api/v1/orders', ['order_type' => 'takeaway'])->assertCreated()->json('data.id');
        $this->api('PUT', "/api/v1/orders/{$id}", ['items' => [
            ['variant_id' => $burger->id, 'quantity' => 2],
            ['variant_id' => $juice->id, 'quantity' => 1],
        ]])->assertOk()->assertJsonPath('data.total', 282000);

        $this->order = Order::findOrFail($id);
    }

    protected function method(string $code, string $name, bool $drawer): PaymentMethod
    {
        $method = PaymentMethod::where('code', $code)->first()
            ?? PaymentMethod::create(['tenant_id' => $this->tenant->id, 'name' => $name, 'code' => $code, 'is_active' => true]);
        $method->update(['opens_drawer' => $drawer]);

        return $method;
    }

    protected function variant(string $name, int $price, ?int $taxId): MenuItemVariant
    {
        $item = MenuItem::create(['tenant_id' => $this->tenant->id, 'name' => $name, 'tax_id' => $taxId, 'is_active' => true, 'is_available' => true]);

        return MenuItemVariant::create([
            'tenant_id' => $this->tenant->id, 'menu_item_id' => $item->id, 'name' => 'Regular',
            'price' => $price, 'is_default' => true, 'is_active' => true,
        ]);
    }

    protected function api(string $method, string $uri, array $data = [])
    {
        return $this->actingAs($this->user, 'user')->json($method, $uri, $data);
    }

    protected function paySplit(OrderSplit $split, PaymentMethod $method, int $amount)
    {
        return $this->api('POST', "/api/v1/orders/{$this->order->id}/splits/{$split->id}/pay", [
            'payments' => [['payment_method_id' => $method->id, 'amount' => $amount]],
            'print' => false,
        ]);
    }

    /** @return array<string, int> account code => debit - credit, for this order's sale */
    protected function journal(): array
    {
        return DB::table('journal_entries as j')
            ->join('accounts as a', 'a.id', '=', 'j.account_id')
            ->where('j.source_id', $this->order->id)
            ->groupBy('a.code')
            ->selectRaw('a.code, SUM(j.debit) - SUM(j.credit) as net')
            ->pluck('net', 'code')
            ->map(fn ($v) => (int) $v)
            ->all();
    }

    public function test_even_shares_cover_the_whole_bill_including_tax(): void
    {
        $this->api('POST', "/api/v1/orders/{$this->order->id}/splits/evenly", ['people' => 2])
            ->assertCreated()
            ->assertJsonPath('data.payable', 282000)
            ->assertJsonPath('data.splits.0.amount', 141000)
            ->assertJsonPath('data.splits.1.amount', 141000);
    }

    public function test_by_item_shares_carry_the_tax_of_their_own_lines(): void
    {
        $lines = $this->order->activeItems()->get()->keyBy('name');

        $this->api('POST', "/api/v1/orders/{$this->order->id}/splits/by-item", ['groups' => [
            ['label' => 'Burgers', 'order_item_ids' => [$lines['Burger']->id]],
            ['label' => 'Juice', 'order_item_ids' => [$lines['Juice']->id]],
        ]])
            ->assertCreated()
            // Rs 2,000 + 16% = Rs 2,320; the juice carries no tax.
            ->assertJsonPath('data.splits.0.amount', 232000)
            ->assertJsonPath('data.splits.1.amount', 50000);
    }

    public function test_each_share_is_a_real_payment_and_the_sale_is_booked_once_in_full(): void
    {
        $this->api('POST', "/api/v1/orders/{$this->order->id}/splits/evenly", ['people' => 2])->assertCreated();
        [$first, $second] = $this->order->splits()->orderBy('sequence')->get()->all();

        // First guest pays cash: money in, bill still open, nothing booked yet.
        $this->paySplit($first, $this->cash, 141000)
            ->assertOk()
            ->assertJsonPath('data.amount_paid', 141000)
            ->assertJsonPath('data.splits.0.status', 'paid');

        $payment = Payment::where('order_id', $this->order->id)->sole();
        $this->assertSame($first->id, $payment->order_split_id);
        $this->assertSame(Order::STATUS_OPEN, $this->order->fresh()->status);
        $this->assertSame([], $this->journal());
        $this->assertSame(141000, app(RegisterSessionService::class)->cashSales($this->session), 'the share is drawer cash already');

        // Second guest pays by card: the bill completes and is booked with both tenders.
        $this->paySplit($second, $this->card, 141000)->assertOk();

        $order = $this->order->fresh();
        $this->assertSame(Order::STATUS_COMPLETED, $order->status);
        $this->assertSame(1, Invoice::where('order_id', $order->id)->count());
        $this->assertSame(282000, (int) Payment::where('order_id', $order->id)->sum('amount'));
        $this->assertSame(32000, (int) Payment::where('order_id', $order->id)->sum('tax_attributed'), 'the shares carry the whole tax');

        $journal = $this->journal();
        $this->assertSame(-250000, $journal['4100'] ?? null, 'Food Sales credited with the whole net sale');
        $this->assertSame(-32000, $journal['2130'] ?? null, 'Output tax credited in full');
        $this->assertSame(282000, array_sum(array_filter($journal, fn ($net, $code) => str_starts_with((string) $code, '11'), ARRAY_FILTER_USE_BOTH)) - ($journal['1140'] ?? 0),
            'cash and bank together received the whole bill');
    }

    public function test_cash_rounding_is_booked_apart_from_food_sales(): void
    {
        // [rounding increment, what the guest pays, rounding]: Rs 2,820 to the
        // nearest Rs 50 is Rs 2,800; to the nearest Rs 40 it is Rs 2,840.
        foreach ([[5000, 280000, -2000], [4000, 284000, 2000]] as [$increment, $payable, $rounding]) {
            config(['pos.rounding_increment' => $increment]);

            $id = $this->api('POST', '/api/v1/orders', ['order_type' => 'takeaway'])->assertCreated()->json('data.id');
            $this->api('PUT', "/api/v1/orders/{$id}", ['items' => $this->order->activeItems()->get()
                ->map(fn ($i) => ['variant_id' => $i->variant_id, 'quantity' => $i->quantity])->all()])
                ->assertOk()->assertJsonPath('data.total', $payable);

            $this->api('POST', "/api/v1/orders/{$id}/pay", [
                'payments' => [['payment_method_id' => $this->card->id, 'amount' => $payable]],
                'print' => false,
            ])->assertOk();

            $this->order = Order::findOrFail($id);
            $journal = $this->journal();
            $this->assertSame(-250000, $journal['4100'] ?? null, "Food Sales is the net sale, not the rounding (increment {$increment})");
            $this->assertSame(-$rounding, $journal['4600'] ?? null, "the rounding sits in Other Income (increment {$increment})");
            $this->assertSame(0, array_sum($journal), 'the entry balances');
        }
    }

    public function test_a_share_must_be_paid_in_full_and_only_once(): void
    {
        $this->api('POST', "/api/v1/orders/{$this->order->id}/splits/evenly", ['people' => 2])->assertCreated();
        $first = $this->order->splits()->orderBy('sequence')->first();

        $this->paySplit($first, $this->cash, 100000)->assertStatus(422);
        $this->paySplit($first, $this->cash, 141000)->assertOk();
        $this->paySplit($first, $this->cash, 141000)->assertStatus(422);

        $this->assertSame(1, Payment::where('order_id', $this->order->id)->count());
    }

    public function test_a_partly_paid_bill_cannot_be_changed_resplit_or_voided(): void
    {
        $this->api('POST', "/api/v1/orders/{$this->order->id}/splits/evenly", ['people' => 2])->assertCreated();
        $first = $this->order->splits()->orderBy('sequence')->first();
        $this->paySplit($first, $this->cash, 141000)->assertOk();

        $this->api('PUT', "/api/v1/orders/{$this->order->id}", ['items' => []])->assertStatus(422);
        $this->api('POST', "/api/v1/orders/{$this->order->id}/discount", ['type' => 'percent', 'value' => 10])->assertStatus(422);
        $this->api('POST', "/api/v1/orders/{$this->order->id}/splits/evenly", ['people' => 3])->assertStatus(422);
        $this->api('POST', "/api/v1/orders/{$this->order->id}/void", ['reason' => 'test'])->assertStatus(422);

        $this->assertSame(Order::STATUS_OPEN, $this->order->fresh()->status);
    }
}
