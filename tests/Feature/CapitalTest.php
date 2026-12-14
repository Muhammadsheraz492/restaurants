<?php

namespace Tests\Feature;

use App\Models\JournalEntry;
use App\Models\Tenant;
use App\Models\User;
use App\Services\LedgerService;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Owner capital. A withdrawal is cash leaving the till, so it gets the same
 * shortfall guard as any other cash payout, and a mistaken one can be undone
 * from the journal — the Capital screen posts it with no source document.
 */
class CapitalTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Capital Test Restaurant',
            'slug' => 'capital-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@capital.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($tenant->id);

        $this->user = User::where('tenant_id', $tenant->id)->firstOrFail();

        // Rs 75,090 in Cash in Hand.
        $this->movement('invest', 7_509_000)->assertCreated();
    }

    protected function movement(string $kind, int $amount, array $extra = [])
    {
        return $this->actingAs($this->user, 'user')->postJson("/api/v1/accounting/capital/{$kind}", array_merge([
            'cash_account_code' => '1110',
            'business_date' => now()->toDateString(),
            'amount' => $amount,
        ], $extra));
    }

    public function test_a_withdrawal_larger_than_cash_in_hand_is_refused(): void
    {
        // Rs 10,000,000 out of Rs 75,090 — refused, and there is no override.
        foreach ([[], ['confirm_overdraw' => true]] as $extra) {
            $this->movement('withdraw', 1_000_000_000, $extra)
                ->assertStatus(422)
                ->assertJsonPath('message', 'Cash in Hand holds Rs 75,090.00, so Rs 10,000,000.00 cannot be withdrawn from it.');
        }

        $this->assertSame(7_509_000, app(LedgerService::class)->cashInHand());
        $this->assertSame(0, JournalEntry::where('entry_type', JournalEntry::TYPE_WITHDRAWAL)->count());
    }

    public function test_the_whole_balance_can_be_withdrawn(): void
    {
        $this->movement('withdraw', 7_509_000)->assertCreated();

        $this->assertSame(0, app(LedgerService::class)->cashInHand());
    }

    public function test_a_withdrawal_within_cash_in_hand_posts_straight_away(): void
    {
        $this->movement('withdraw', 500_000)->assertCreated();

        $this->assertSame(7_009_000, app(LedgerService::class)->cashInHand());
    }

    public function test_a_mistaken_withdrawal_can_be_reversed_from_the_journal(): void
    {
        $reference = $this->movement('withdraw', 500_000)->assertCreated()->json('data.reference');

        $this->actingAs($this->user, 'user')
            ->postJson("/api/v1/accounting/journal/{$reference}/reverse")
            ->assertCreated();

        $this->assertSame(7_509_000, app(LedgerService::class)->cashInHand());

        // The Capital screen's total nets the reversal off.
        $this->actingAs($this->user, 'user')->getJson('/api/v1/accounting/capital')
            ->assertOk()
            ->assertJsonPath('data.totals.withdrawn', 0);
    }
}
