<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\Tenant;
use App\Models\User;
use App\Services\BusinessDayService;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Accounting issues as QA found them (ACC-008 and ACC-010 are screen-only).
 */
class AccountingQaFixesTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Accounting Restaurant',
            'slug' => 'accounting-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@accounting.test',
            'admin_password' => 'password',
        ]);
        app(TenantContext::class)->set($this->tenant->id);
        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
    }

    protected function api(string $method, string $uri, array $data = [])
    {
        return $this->actingAs($this->user, 'user')->json($method, "/api/v1/accounting/{$uri}", $data);
    }

    protected function journal(array $rows, ?string $date = null)
    {
        return $this->api('POST', 'journal', ['business_date' => $date ?? BusinessDayService::today(), 'rows' => $rows]);
    }

    /* ---- ACC-004 --------------------------------------------------------- */

    public function test_a_new_account_needs_a_code_in_its_types_range_and_sits_under_its_header(): void
    {
        $this->api('POST', 'accounts', ['code' => 'ABC', 'name' => 'QA-Alpha', 'type' => 'expense'])->assertStatus(422)->assertJsonValidationErrors('code');
        $this->api('POST', 'accounts', ['code' => '-1', 'name' => 'QA-neg', 'type' => 'expense'])->assertStatus(422)->assertJsonValidationErrors('code');
        $this->api('POST', 'accounts', ['code' => '7560', 'name' => 'QA-Asset', 'type' => 'asset'])->assertStatus(422)
            ->assertJsonValidationErrors(['code' => "An asset account's code starts with 1."]);
        $this->api('POST', 'accounts', ['code' => '1561', 'name' => 'QA-Income', 'type' => 'income'])->assertStatus(422)
            ->assertJsonValidationErrors(['code' => "An income account's code starts with 4."]);
        $this->api('POST', 'accounts', ['code' => '1562', 'name' => 'QA-Liability', 'type' => 'liability'])->assertStatus(422)
            ->assertJsonValidationErrors(['code' => "A liability account's code starts with 2."]);

        $this->api('POST', 'accounts', ['code' => '7550', 'name' => 'QA-Misc Expense', 'type' => 'expense'])->assertCreated();
        $account = Account::where('code', '7550')->firstOrFail();
        $this->assertSame('7000', $account->parent?->code);

        // A new asset account can be given an opening balance.
        $this->api('POST', 'accounts', ['code' => '1195', 'name' => 'QA-Asset', 'type' => 'asset'])->assertCreated();
        $codes = collect($this->api('GET', 'capital/opening')->json('data.accounts'))->pluck('code');
        $this->assertContains('1195', $codes);
    }

    /* ---- ACC-005 --------------------------------------------------------- */

    public function test_an_account_can_be_renamed_deactivated_and_an_unused_one_deleted(): void
    {
        $id = $this->api('POST', 'accounts', ['code' => '7550', 'name' => 'QA-Misc', 'type' => 'expense'])->json('data.id');

        $this->api('PUT', "accounts/{$id}", ['name' => 'QA-Misc Expense', 'is_active' => false])->assertOk()
            ->assertJsonPath('data.name', 'QA-Misc Expense')->assertJsonPath('data.is_active', false);

        $this->api('DELETE', "accounts/{$id}")->assertOk();
        $this->assertNull(Account::find($id));

        // A system account, or one with postings, stays.
        $cash = Account::where('code', '1110')->firstOrFail();
        $this->api('DELETE', "accounts/{$cash->id}")->assertStatus(422);
    }

    /* ---- ACC-006 --------------------------------------------------------- */

    public function test_one_account_cannot_be_on_both_sides(): void
    {
        $this->journal([['account_code' => '6110', 'debit' => 50000], ['account_code' => '6110', 'credit' => 50000]])
            ->assertStatus(422)->assertJsonValidationErrors('rows');
    }

    /* ---- ACC-007 --------------------------------------------------------- */

    public function test_a_header_account_takes_no_postings(): void
    {
        $this->journal([['account_code' => '6000', 'debit' => 10000], ['account_code' => '1120', 'credit' => 10000]])
            ->assertStatus(422);
        $this->assertSame(0, JournalEntry::whereHas('account', fn ($q) => $q->where('code', '6000'))->count());
    }

    /* ---- ACC-009 --------------------------------------------------------- */

    public function test_no_future_entries_and_a_reversal_is_never_dated_before_its_original(): void
    {
        $future = now()->addYear()->toDateString();
        $this->journal([['account_code' => '6110', 'debit' => 10000], ['account_code' => '1120', 'credit' => 10000]], $future)
            ->assertStatus(422)->assertJsonValidationErrors('business_date');

        // An entry dated earlier cannot be reversed on a date before it.
        $date = now()->subDays(3)->toDateString();
        $reference = $this->journal([['account_code' => '6110', 'debit' => 10000], ['account_code' => '1120', 'credit' => 10000]], $date)
            ->assertCreated()->json('data.reference');
        $this->api('POST', "journal/{$reference}/reverse", ['business_date' => now()->subDays(5)->toDateString()])
            ->assertStatus(422)->assertJsonValidationErrors('business_date');
        $this->api('POST', "journal/{$reference}/reverse")->assertCreated();
    }

    /* ---- ACC-011 --------------------------------------------------------- */

    public function test_an_opening_balance_draft_can_be_cleared(): void
    {
        $opening = $this->api('GET', 'capital/opening')->json('data');
        $petty = collect($opening['accounts'])->firstWhere('code', '1115');

        $this->api('POST', 'capital/opening/save', ['entry_id' => $opening['entry']['id'], 'lines' => [$petty['id'] => 100000]])->assertOk();
        // Everything cleared: an empty draft is a draft, not an error.
        $this->api('POST', 'capital/opening/save', ['entry_id' => $opening['entry']['id'], 'lines' => []])->assertOk();
        $this->api('POST', 'capital/opening/save', ['entry_id' => $opening['entry']['id'], 'lines' => [$petty['id'] => 0]])->assertOk();
        $this->assertSame(0, collect($this->api('GET', 'capital/opening')->json('data.accounts'))->firstWhere('code', '1115')['amount']);
    }

    /* ---- ACC-014 --------------------------------------------------------- */

    public function test_finalize_posts_only_what_is_on_screen_and_saved(): void
    {
        $opening = $this->api('GET', 'capital/opening')->json('data');
        $id = $opening['entry']['id'];
        $account = fn (string $code) => collect($opening['accounts'])->firstWhere('code', $code)['id'];
        $this->api('POST', 'capital/opening/save', ['entry_id' => $id, 'lines' => [$account('1115') => 100000]])->assertOk();

        // Run 2: Rs 2,000 typed for Cash at Bank but not saved, and a negative amount.
        $this->api('POST', 'capital/opening/finalize', ['entry_id' => $id, 'lines' => [$account('1115') => 100000, $account('1120') => 200000]])
            ->assertStatus(422)->assertJsonValidationErrors('lines');
        $this->api('POST', 'capital/opening/finalize', ['entry_id' => $id, 'lines' => [$account('1115') => -50000]])
            ->assertStatus(422)->assertJsonValidationErrors('lines.'.$account('1115'));
        $this->assertSame('draft', $this->api('GET', 'capital/opening')->json('data.entry.status'));

        // What is on screen is what was saved: it posts.
        $this->api('POST', 'capital/opening/finalize', ['entry_id' => $id, 'lines' => [$account('1115') => 100000, $account('1120') => 0]])->assertOk();
        $this->assertSame('posted', $this->api('GET', 'capital/opening')->json('data.entry.status'));
    }
}
