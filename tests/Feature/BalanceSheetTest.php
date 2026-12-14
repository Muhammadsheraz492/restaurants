<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Services\LedgerService;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The balance sheet reads every account in its SECTION's direction, not the
 * account's own: a debit-normal equity account (Owner's Drawings) or a
 * credit-normal asset (Accumulated Depreciation) reduces its section.
 */
class BalanceSheetTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Balance Sheet Restaurant',
            'slug' => 'balance-sheet-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@balance-sheet.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);

        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
    }

    public function test_owner_drawings_reduce_equity_and_the_sheet_balances(): void
    {
        $this->movement('invest', 10_000_000);   // Rs 100,000
        $this->movement('withdraw', 500_000);    // Rs 5,000

        $sheet = $this->sheet();

        $this->assertSame(9_500_000, $sheet['assets']['total']);
        $this->assertSame(9_500_000, $sheet['equity']['total']);
        $this->assertSame(9_500_000, $sheet['total_liabilities_and_equity']);
        $this->assertTrue($sheet['is_balanced']);

        // Drawings show as a deduction on the equity side.
        $drawings = collect($sheet['equity']['accounts'])->firstWhere('code', LedgerService::ACC_OWNER_DRAWINGS);
        $this->assertSame(-500_000, $drawings['amount']);
    }

    public function test_accumulated_depreciation_reduces_assets(): void
    {
        $this->movement('invest', 1_000_000);

        // Rs 2,000 of depreciation: Dr expense · Cr Accumulated Depreciation.
        app(LedgerService::class)->post([
            ['account_code' => '6350', 'debit' => 200_000],
            ['account_code' => '1215', 'credit' => 200_000],
        ], now()->toDateString());

        $sheet = $this->sheet();

        $this->assertSame(800_000, $sheet['assets']['total']);
        $this->assertSame(800_000, $sheet['total_liabilities_and_equity']);
        $this->assertTrue($sheet['is_balanced']);

        $depreciation = collect($sheet['assets']['accounts'])->firstWhere('code', '1215');
        $this->assertSame(-200_000, $depreciation['amount']);
    }

    protected function movement(string $kind, int $amount): void
    {
        $this->actingAs($this->user, 'user')->postJson("/api/v1/accounting/capital/{$kind}", [
            'cash_account_code' => '1110',
            'business_date' => now()->toDateString(),
            'amount' => $amount,
        ])->assertSuccessful();
    }

    protected function sheet(): array
    {
        $response = $this->actingAs($this->user, 'user')
            ->getJson('/api/v1/accounting/reports/balance-sheet?date='.now()->toDateString())
            ->assertOk();

        return $response->json('data') ?? $response->json();
    }
}
