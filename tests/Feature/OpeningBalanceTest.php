<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Branch;
use App\Models\JournalEntry;
use App\Models\OpeningBalanceEntry;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The Capital screen's Opening Balance worksheet (mirrors the inventory-pos
 * reference app): one per-tenant draft grid of balance-sheet accounts, saved
 * freely, then FINALIZED — which posts one balanced journal entry whose plug
 * lands on Opening Balance Equity (3500) and locks the worksheet forever.
 */
class OpeningBalanceTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Opening Test Restaurant',
            'slug' => 'opening-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@opening.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);

        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
        Branch::where('tenant_id', $this->tenant->id)->firstOrFail();
    }

    public function test_the_screen_creates_a_draft_and_lists_the_balance_sheet_accounts(): void
    {
        $response = $this->actingAs($this->user, 'user')->getJson('/api/v1/accounting/capital/opening');

        $response->assertOk()
            ->assertJsonPath('data.entry.status', 'draft');

        $accounts = $response->json('data.accounts');
        $this->assertGreaterThan(40, count($accounts));

        $codes = collect($accounts)->pluck('code');
        // The plug account is computed, never entered by hand.
        $this->assertNotContains('3500', $codes);
        $this->assertContains('1110', $codes);
        $this->assertContains('2110', $codes);
        $this->assertContains('3100', $codes);

        $this->assertSame('3500', $response->json('data.plug.code'));
        $this->assertSame(0, $response->json('data.totals.plug_amount'));
    }

    public function test_saving_lines_replaces_the_previous_draft(): void
    {
        $entryId = $this->entryId();
        $cashId = $this->accountId('1110');

        $this->actingAs($this->user, 'user')->postJson('/api/v1/accounting/capital/opening/save', [
            'entry_id' => $entryId,
            'lines' => [$cashId => 1_500_000],
        ])->assertOk()
            ->assertJsonPath('data.totals.debit', 1_500_000)
            ->assertJsonPath('data.totals.credit', 0)
            ->assertJsonPath('data.totals.plug_amount', 1_500_000);

        // Re-saving with a different figure replaces, not doubles.
        $this->actingAs($this->user, 'user')->postJson('/api/v1/accounting/capital/opening/save', [
            'entry_id' => $entryId,
            'lines' => [$cashId => 2_000_000],
        ])->assertOk()
            ->assertJsonPath('data.totals.debit', 2_000_000);

        $this->assertSame(1, OpeningBalanceEntry::findOrFail($entryId)->lines()->count());
    }

    public function test_the_plug_account_cannot_be_entered_manually(): void
    {
        $entryId = $this->entryId();
        $plugId = $this->accountId('3500');

        $this->actingAs($this->user, 'user')->postJson('/api/v1/accounting/capital/opening/save', [
            'entry_id' => $entryId,
            'lines' => [$plugId => 500_000],
        ])->assertStatus(422);
    }

    public function test_finalizing_posts_one_balanced_entry_with_the_plug_on_opening_balance_equity(): void
    {
        $entryId = $this->entryId();
        $cashId = $this->accountId('1110');

        $this->actingAs($this->user, 'user')->postJson('/api/v1/accounting/capital/opening/save', [
            'entry_id' => $entryId,
            'lines' => [$cashId => 1_500_000],
        ])->assertOk();

        $response = $this->actingAs($this->user, 'user')->postJson('/api/v1/accounting/capital/opening/finalize', [
            'entry_id' => $entryId,
        ]);

        $response->assertOk()
            ->assertJsonPath('data.entry.status', 'posted')
            ->assertJsonPath('data.totals.debit', 1_500_000)
            ->assertJsonPath('data.totals.credit', 1_500_000)
            ->assertJsonPath('data.totals.balanced', true);

        $reference = $response->json('data.entry.reference');
        $this->assertStringStartsWith('JE-', $reference);

        // The journal carries exactly the two rows: Dr cash, Cr Opening
        // Balance Equity.
        $rows = JournalEntry::where('reference', $reference)->get();
        $this->assertSame(2, $rows->count());
        $this->assertSame(1_500_000, (int) $rows->where('account_id', $cashId)->sum('debit'));
        $this->assertSame(1_500_000, (int) $rows->where('account_id', $this->accountId('3500'))->sum('credit'));

        // The worksheet itself shows the complete picture, plug line included.
        $entry = OpeningBalanceEntry::findOrFail($entryId);
        $this->assertTrue($entry->isPosted());
        $this->assertSame(2, $entry->lines()->count());
        $this->assertSame(1_500_000, (int) $entry->total_debit);
        $this->assertSame(1_500_000, (int) $entry->total_credit);
    }

    public function test_a_balanced_worksheet_finalizes_without_a_plug_line(): void
    {
        $entryId = $this->entryId();
        $cashId = $this->accountId('1110');
        $capitalId = $this->accountId('3100');

        $this->actingAs($this->user, 'user')->postJson('/api/v1/accounting/capital/opening/save', [
            'entry_id' => $entryId,
            'lines' => [$cashId => 500_000, $capitalId => 500_000],
        ])->assertOk()
            ->assertJsonPath('data.totals.plug_amount', 0);

        $response = $this->actingAs($this->user, 'user')->postJson('/api/v1/accounting/capital/opening/finalize', [
            'entry_id' => $entryId,
        ]);

        $response->assertOk();

        $rows = JournalEntry::where('reference', $response->json('data.entry.reference'))->get();
        // Cash + owner's capital only — no Opening Balance Equity line.
        $this->assertSame(2, $rows->count());
        $this->assertSame(0, (int) $rows->where('account_id', $this->accountId('3500'))->sum('debit'));
        $this->assertSame(0, (int) $rows->where('account_id', $this->accountId('3500'))->sum('credit'));
    }

    public function test_nothing_can_be_saved_or_finalized_after_the_worksheet_is_posted(): void
    {
        $entryId = $this->entryId();
        $cashId = $this->accountId('1110');

        $this->actingAs($this->user, 'user')->postJson('/api/v1/accounting/capital/opening/save', [
            'entry_id' => $entryId,
            'lines' => [$cashId => 900_000],
        ])->assertOk();

        $this->actingAs($this->user, 'user')->postJson('/api/v1/accounting/capital/opening/finalize', [
            'entry_id' => $entryId,
        ])->assertOk();

        $this->actingAs($this->user, 'user')->postJson('/api/v1/accounting/capital/opening/save', [
            'entry_id' => $entryId,
            'lines' => [$cashId => 1_000_000],
        ])->assertStatus(422);

        $this->actingAs($this->user, 'user')->postJson('/api/v1/accounting/capital/opening/finalize', [
            'entry_id' => $entryId,
        ])->assertStatus(422);
    }

    public function test_an_empty_worksheet_refuses_to_finalize(): void
    {
        $entryId = $this->entryId();

        $this->actingAs($this->user, 'user')->postJson('/api/v1/accounting/capital/opening/finalize', [
            'entry_id' => $entryId,
        ])->assertStatus(422)
            ->assertJsonPath('message', 'Add at least one account balance before finalizing.');
    }

    public function test_the_screen_reads_a_finalized_worksheet_back_as_posted(): void
    {
        $entryId = $this->entryId();
        $cashId = $this->accountId('1110');

        $this->actingAs($this->user, 'user')->postJson('/api/v1/accounting/capital/opening/save', [
            'entry_id' => $entryId,
            'lines' => [$cashId => 750_000],
        ])->assertOk();
        $this->actingAs($this->user, 'user')->postJson('/api/v1/accounting/capital/opening/finalize', [
            'entry_id' => $entryId,
        ])->assertOk();

        $response = $this->actingAs($this->user, 'user')->getJson('/api/v1/accounting/capital/opening');

        $response->assertOk()
            ->assertJsonPath('data.entry.status', 'posted');
        // No second draft is invented once the worksheet is locked.
        $this->assertSame(1, OpeningBalanceEntry::count());
        $this->assertSame(750_000, $response->json('data.totals.debit'));
        $this->assertSame(750_000, $response->json('data.totals.credit'));
    }

    public function test_the_worksheet_records_a_branch_even_when_the_owner_belongs_to_none(): void
    {
        // An owner or head-office admin is usually not tied to one branch. The
        // worksheet — and the posting it eventually makes — still has to belong
        // somewhere, or it lands in no branch's books at all.
        $this->user->forceFill(['branch_id' => null])->save();
        $branchId = Branch::where('tenant_id', $this->tenant->id)->value('id');

        $entryId = $this->entryId();
        $this->assertSame($branchId, OpeningBalanceEntry::find($entryId)->branch_id);

        $this->actingAs($this->user, 'user')->postJson('/api/v1/accounting/capital/opening/save', [
            'entry_id' => $entryId,
            'lines' => [$this->accountId('1110') => 500_000],
        ])->assertOk();

        $this->actingAs($this->user, 'user')->postJson('/api/v1/accounting/capital/opening/finalize', [
            'entry_id' => $entryId,
        ])->assertOk();

        $entry = OpeningBalanceEntry::find($entryId);
        $this->assertSame($branchId, $entry->branch_id);
        // Every row of the posting it made belongs to that branch too.
        $this->assertTrue(
            JournalEntry::where('reference', $entry->reference)->get()
                ->every(fn (JournalEntry $e) => $e->branch_id === $branchId),
        );
    }

    /* ---- Helpers --------------------------------------------------------- */

    protected function entryId(): int
    {
        return $this->actingAs($this->user, 'user')->getJson('/api/v1/accounting/capital/opening')
            ->assertOk()
            ->json('data.entry.id');
    }

    protected function accountId(string $code): int
    {
        return (int) Account::where('code', $code)->value('id');
    }
}
