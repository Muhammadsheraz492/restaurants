<?php

namespace Tests\Feature;

use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\Tenant;
use App\Models\User;
use App\Services\LedgerService;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Cash handed to a supplier has to be in Cash in Hand to hand over — or the
 * person paying has seen the balance and confirmed.
 */
class CashPayoutTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $user;

    protected Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Cash Payout Restaurant',
            'slug' => 'cash-payout',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@cash-payout.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);
        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
        $this->supplier = Supplier::create(['name' => 'Mill', 'code' => Supplier::nextCode(), 'payment_terms_days' => 0, 'is_active' => true]);

        // Rs 1,000 in the till's books.
        app(LedgerService::class)->post([
            ['account_code' => '1110', 'debit' => 100_000],
            ['account_code' => '3100', 'credit' => 100_000],
        ], now()->toDateString());
    }

    /** The supplier owes nothing here, so overpaying is confirmed unless a test says otherwise. */
    protected function pay(int $amount, string $method, array $extra = [])
    {
        return $this->actingAs($this->user, 'user')->postJson('/api/v1/purchasing/supplier-payments', $extra + [
            'supplier_id' => $this->supplier->id,
            'amount' => $amount,
            'method' => $method,
            'confirm_overpay' => true,
        ]);
    }

    public function test_paying_a_supplier_more_than_is_owed_is_asked_about_first(): void
    {
        $this->pay(5_000, 'bank', ['confirm_overpay' => false])
            ->assertStatus(422)
            ->assertJsonPath('code', 'supplier_overpayment')
            ->assertJsonPath('confirm', 'confirm_overpay')
            ->assertJsonPath('owed', 0);
        $this->assertSame(0, SupplierPayment::count());

        // Confirmed, it goes through and the rest is held as an advance.
        $this->pay(5_000, 'bank')->assertCreated();
    }

    public function test_a_cash_payment_within_cash_in_hand_goes_through(): void
    {
        $this->pay(100_000, 'cash')->assertCreated();
        $this->assertSame(0, app(LedgerService::class)->cashInHand());
    }

    public function test_a_cash_payment_beyond_cash_in_hand_is_asked_about_first(): void
    {
        $this->pay(150_000, 'cash')
            ->assertStatus(422)
            ->assertJsonPath('code', 'cash_shortfall')
            ->assertJsonPath('cash_balance', 100_000)
            ->assertJsonPath('amount', 150_000);
        $this->assertSame(0, SupplierPayment::count());

        $this->pay(150_000, 'cash', ['confirm_overdraw' => true])->assertCreated();
        $this->assertSame(-50_000, app(LedgerService::class)->cashInHand());
    }

    public function test_a_bank_payment_is_not_held_to_cash_in_hand(): void
    {
        $this->pay(500_000, 'bank')->assertCreated();
    }
}
