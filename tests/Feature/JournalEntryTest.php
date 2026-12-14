<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Branch;
use App\Models\Expense;
use App\Models\JournalEntry;
use App\Models\Tenant;
use App\Models\User;
use App\Services\LedgerService;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The journal screen: what a posting SAYS it is, and how it is undone.
 *
 * Every posting carries an entry type — the business label the list shows
 * (Sale, Purchase, Expense) — stamped by whatever produced it, and only
 * General/Adjustment can be claimed by hand. Reversal is append-only: the
 * original is never edited, a mirror posting is written and the original is
 * marked reversed so it cannot be undone twice.
 */
class JournalEntryTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Journal Test Restaurant',
            'slug' => 'journal-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@journal.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);

        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
        Branch::where('tenant_id', $this->tenant->id)->firstOrFail();
    }

    /** A balanced two-line manual posting, returning its reference. */
    protected function postManual(array $overrides = []): string
    {
        $response = $this->actingAs($this->user, 'user')->postJson('/api/v1/accounting/journal', array_merge([
            'business_date' => now()->toDateString(),
            'description' => 'Owner topped up the float',
            'rows' => [
                ['account_code' => '1110', 'debit' => 100_000, 'credit' => 0],
                ['account_code' => '3100', 'debit' => 0, 'credit' => 100_000],
            ],
        ], $overrides));

        $response->assertStatus(201);

        return $response->json('data.reference');
    }

    public function test_a_journal_line_is_a_debit_or_a_credit_never_both_or_neither(): void
    {
        $post = fn (array $rows) => $this->actingAs($this->user, 'user')->postJson('/api/v1/accounting/journal', [
            'business_date' => now()->toDateString(),
            'rows' => $rows,
        ]);

        // Both sides on one line: balanced, and meaningless.
        $post([
            ['account_code' => '1115', 'debit' => 10_000, 'credit' => 10_000],
            ['account_code' => '1110', 'debit' => 5_000, 'credit' => 0],
            ['account_code' => '3100', 'debit' => 0, 'credit' => 5_000],
        ])->assertStatus(422)->assertJsonValidationErrors('rows.0.debit');

        // An account with no figure is a line nobody finished.
        $post([
            ['account_code' => '1110', 'debit' => 5_000, 'credit' => 0],
            ['account_code' => '3100', 'debit' => 0, 'credit' => 5_000],
            ['account_code' => '1115', 'debit' => 0, 'credit' => 0],
        ])->assertStatus(422)->assertJsonValidationErrors('rows.2.debit');

        $this->assertSame(0, JournalEntry::count());
    }

    public function test_a_manual_posting_defaults_to_general_and_takes_the_entry_description(): void
    {
        $reference = $this->postManual();

        $lines = JournalEntry::where('reference', $reference)->get();

        $this->assertCount(2, $lines);
        $this->assertTrue($lines->every(fn (JournalEntry $e) => $e->entry_type === JournalEntry::TYPE_GENERAL));
        // A line without its own narration inherits the entry's.
        $this->assertTrue($lines->every(fn (JournalEntry $e) => $e->description === 'Owner topped up the float'));
    }

    public function test_a_line_keeps_its_own_description_over_the_entrys(): void
    {
        $reference = $this->postManual([
            'description' => 'Entry narration',
            'rows' => [
                ['account_code' => '1110', 'debit' => 100_000, 'credit' => 0, 'description' => 'Into the till'],
                ['account_code' => '3100', 'debit' => 0, 'credit' => 100_000],
            ],
        ]);

        $lines = JournalEntry::where('reference', $reference)->with('account')->get();

        $this->assertSame('Into the till', $lines->firstWhere('account.code', '1110')->description);
        $this->assertSame('Entry narration', $lines->firstWhere('account.code', '3100')->description);
    }

    public function test_a_manual_posting_can_be_an_adjustment(): void
    {
        $reference = $this->postManual(['entry_type' => JournalEntry::TYPE_ADJUSTMENT]);

        $this->assertSame(
            JournalEntry::TYPE_ADJUSTMENT,
            JournalEntry::where('reference', $reference)->first()->entry_type,
        );
    }

    public function test_a_document_type_cannot_be_claimed_by_a_manual_posting(): void
    {
        // Sale, Purchase and the rest are stamped by the document that posts
        // them — letting a person pick one would make the journal lie.
        $this->actingAs($this->user, 'user')->postJson('/api/v1/accounting/journal', [
            'business_date' => now()->toDateString(),
            'entry_type' => JournalEntry::TYPE_SALES,
            'rows' => [
                ['account_code' => '1110', 'debit' => 100_000, 'credit' => 0],
                ['account_code' => '4100', 'debit' => 0, 'credit' => 100_000],
            ],
        ])->assertStatus(422);
    }

    public function test_a_document_stamps_its_own_type(): void
    {
        $this->actingAs($this->user, 'user')->postJson('/api/v1/accounting/expenses', [
            'amount' => 50_000,
            'paid_to' => 'Gas cylinder',
            'payment_method' => 'cash',
            // No cash has been put in this empty tenant's books.
            'confirm_overdraw' => true,
        ])->assertStatus(201);

        $expense = Expense::firstOrFail();
        $lines = JournalEntry::where('source_type', Expense::class)->where('source_id', $expense->id)->get();

        $this->assertCount(2, $lines);
        $this->assertTrue($lines->every(fn (JournalEntry $e) => $e->entry_type === JournalEntry::TYPE_EXPENSE));
    }

    public function test_reversing_writes_the_mirror_image_and_leaves_the_original_alone(): void
    {
        $reference = $this->postManual();
        $original = JournalEntry::where('reference', $reference)->with('account')->get();

        $response = $this->actingAs($this->user, 'user')
            ->postJson("/api/v1/accounting/journal/{$reference}/reverse", ['description' => 'Posted to the wrong account'])
            ->assertStatus(201);

        $mirrorReference = $response->json('data.reference');
        $mirror = JournalEntry::where('reference', $mirrorReference)->with('account')->get();

        $this->assertNotSame($reference, $mirrorReference);
        $this->assertTrue($mirror->every(fn (JournalEntry $e) => $e->entry_type === JournalEntry::TYPE_REVERSAL));
        $this->assertTrue($mirror->every(fn (JournalEntry $e) => $e->reversal_of === $reference));

        // Each side is swapped, and the pair nets to nothing.
        foreach ($original as $line) {
            $mirrored = $mirror->firstWhere('account.code', $line->account->code);
            $this->assertSame((int) $line->debit, (int) $mirrored->credit);
            $this->assertSame((int) $line->credit, (int) $mirrored->debit);
        }

        // The original still says exactly what it said — only that it has been
        // undone is new.
        $reloaded = JournalEntry::where('reference', $reference)->get();
        $this->assertSame((int) $original->sum('debit'), (int) $reloaded->sum('debit'));
        $this->assertTrue($reloaded->every(fn (JournalEntry $e) => $e->reversed_at !== null));
    }

    public function test_an_entry_cannot_be_reversed_twice(): void
    {
        $reference = $this->postManual();

        $this->actingAs($this->user, 'user')
            ->postJson("/api/v1/accounting/journal/{$reference}/reverse")
            ->assertStatus(201);

        $this->actingAs($this->user, 'user')
            ->postJson("/api/v1/accounting/journal/{$reference}/reverse")
            ->assertStatus(422);

        // Only the one mirror was ever written.
        $this->assertSame(1, JournalEntry::where('reversal_of', $reference)->distinct()->count('reference'));
    }

    public function test_a_system_posting_cannot_be_reversed_from_the_journal_screen(): void
    {
        $reference = app(LedgerService::class)->post(
            [
                ['account_code' => '1110', 'debit' => 50_000],
                ['account_code' => '5100', 'credit' => 50_000],
            ],
            now()->toDateString(),
            new Expense,
            $this->user->id,
            Branch::where('tenant_id', $this->tenant->id)->firstOrFail()->id,
            JournalEntry::TYPE_EXPENSE,
        );

        $this->actingAs($this->user, 'user')
            ->postJson("/api/v1/accounting/journal/{$reference}/reverse")
            ->assertStatus(422)
            ->assertJsonFragment(['message' => "{$reference} is a system posting and must be corrected from its source document."]);

        $this->assertSame(0, JournalEntry::where('reversal_of', $reference)->count());
        $this->assertTrue(JournalEntry::where('reference', $reference)->get()->every(
            fn (JournalEntry $entry) => $entry->reversed_at === null,
        ));
    }

    public function test_an_account_code_already_in_use_is_refused_with_a_message(): void
    {
        // 1110 Cash in Hand ships with every chart.
        $this->actingAs($this->user, 'user')->postJson('/api/v1/accounting/accounts', [
            'code' => '1110',
            'name' => 'Duplicate Cash',
            'type' => Account::TYPE_ASSET,
        ])->assertStatus(422)
            ->assertJsonPath('errors.code.0', 'This code is already used by another account.');

        $this->assertSame(1, Account::where('code', '1110')->count());
    }

    public function test_reversing_an_unknown_entry_is_refused(): void
    {
        $this->actingAs($this->user, 'user')
            ->postJson('/api/v1/accounting/journal/JE-NOPENOPE01/reverse')
            ->assertStatus(422);
    }

    public function test_the_list_reports_type_status_and_the_reversal_kpis(): void
    {
        $reference = $this->postManual();
        $this->postManual();

        $this->actingAs($this->user, 'user')
            ->postJson("/api/v1/accounting/journal/{$reference}/reverse")
            ->assertStatus(201);

        $body = $this->actingAs($this->user, 'user')
            ->getJson('/api/v1/accounting/journal')
            ->assertOk()
            ->json();

        // Two manual entries plus the reversal.
        $this->assertSame(3, $body['meta']['kpis']['total_entries']);
        $this->assertSame(1, $body['meta']['kpis']['reversed']);
        $this->assertSame(2, $body['meta']['kpis']['posted']);
        $this->assertSame('Expense', $body['meta']['entry_types'][JournalEntry::TYPE_EXPENSE]);
        $this->assertSame(JournalEntry::MANUAL_TYPES, $body['meta']['manual_types']);

        $reversed = collect($body['data'])->firstWhere('reference', $reference);
        $this->assertSame('reversed', $reversed['status']);
        $this->assertSame('General', $reversed['entry_type_label']);
    }

    public function test_the_list_can_be_filtered_by_type_and_status(): void
    {
        $reference = $this->postManual();
        $this->postManual(['entry_type' => JournalEntry::TYPE_ADJUSTMENT]);
        $this->actingAs($this->user, 'user')->postJson("/api/v1/accounting/journal/{$reference}/reverse");

        $adjustments = $this->actingAs($this->user, 'user')
            ->getJson('/api/v1/accounting/journal?type='.JournalEntry::TYPE_ADJUSTMENT)
            ->assertOk()
            ->json('data');

        $this->assertNotEmpty($adjustments);
        $this->assertTrue(collect($adjustments)->every(fn ($e) => $e['entry_type'] === JournalEntry::TYPE_ADJUSTMENT));

        $reversedOnly = $this->actingAs($this->user, 'user')
            ->getJson('/api/v1/accounting/journal?status=reversed')
            ->assertOk()
            ->json('data');

        $this->assertNotEmpty($reversedOnly);
        $this->assertTrue(collect($reversedOnly)->every(fn ($e) => $e['reference'] === $reference));
    }

    public function test_the_list_never_returns_half_a_posting(): void
    {
        // Whole postings are fetched, never a flat slice of lines — an entry
        // that came back half-written would read as out of balance.
        $this->postManual();
        $this->postManual();

        $rows = collect($this->actingAs($this->user, 'user')
            ->getJson('/api/v1/accounting/journal')
            ->assertOk()
            ->json('data'));

        foreach ($rows->groupBy('reference') as $lines) {
            $this->assertSame(
                (int) collect($lines)->sum('debit'),
                (int) collect($lines)->sum('credit'),
            );
        }
    }
}
