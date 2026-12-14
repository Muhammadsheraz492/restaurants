<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Branch;
use App\Models\ExpenseCategory;
use App\Models\Tenant;
use App\Models\User;
use App\Services\BusinessDayService;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The chart is global; money posted against it is branch-scoped. */
class AccountingBranchScopeTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $user;

    protected Branch $main;

    protected Branch $second;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Accounting Branch Restaurant',
            'slug' => 'accounting-branch-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@accounting-branch.test',
            'admin_password' => 'password',
        ]);
        app(TenantContext::class)->set($this->tenant->id);

        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
        $this->main = Branch::where('tenant_id', $this->tenant->id)->firstOrFail();
        $this->second = Branch::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Second Branch',
            'code' => 'SECOND',
            'is_active' => true,
        ]);

        $this->user->syncBranchMemberships([$this->main->id, $this->second->id], $this->main->id);
        $this->select($this->main);
    }

    public function test_one_global_chart_has_different_branch_balances_and_all_branch_aggregation(): void
    {
        $this->postJournal(10_000);

        $this->select($this->second);
        $this->postJournal(25_000);

        $chart = $this->actingAs($this->user, 'user')->getJson('/api/v1/accounting/accounts')->assertOk();
        $account = collect($chart->json('data'))->firstWhere('code', '6110');
        $this->assertSame(25_000, $account['debit']);
        $this->assertSame(25_000, $account['balance']);
        $this->assertSame(Account::where('tenant_id', $this->tenant->id)->count(), count($chart->json('data')));

        $journal = $this->actingAs($this->user, 'user')->getJson('/api/v1/accounting/journal')->assertOk();
        $this->assertCount(1, collect($journal->json('data'))->pluck('reference')->unique());
        $this->assertSame(['Second Branch'], collect($journal->json('data'))->pluck('branch')->unique()->values()->all());

        $this->select(null);

        $allChart = $this->actingAs($this->user, 'user')->getJson('/api/v1/accounting/accounts')->assertOk();
        $allAccount = collect($allChart->json('data'))->firstWhere('code', '6110');
        $this->assertSame(35_000, $allAccount['debit']);
        $this->assertSame('All branches', $allChart->json('meta.branch.name'));

        $allJournal = $this->actingAs($this->user, 'user')->getJson('/api/v1/accounting/journal')->assertOk();
        $this->assertSame(
            ['Main Branch', 'Second Branch'],
            collect($allJournal->json('data'))->pluck('branch')->unique()->sort()->values()->all(),
        );
    }

    public function test_expense_categories_are_branch_owned_and_codes_remain_tenant_unique(): void
    {
        $mainCategory = $this->actingAs($this->user, 'user')->postJson('/api/v1/accounting/expense-categories', [
            'name' => 'Main-only supplies',
            'bucket' => 'operating',
        ])->assertCreated()->json('data');

        $this->assertSame($this->main->id, $mainCategory['branch_id']);
        $this->assertSame('EXPC-00001', $mainCategory['code']);

        $this->select($this->second);
        $this->actingAs($this->user, 'user')->getJson('/api/v1/accounting/expense-categories')
            ->assertOk()
            ->assertJsonMissing(['name' => 'Main-only supplies']);

        $secondCategory = $this->actingAs($this->user, 'user')->postJson('/api/v1/accounting/expense-categories', [
            'name' => 'Second-only supplies',
            'bucket' => 'operating',
        ])->assertCreated()->json('data');

        $this->assertSame($this->second->id, $secondCategory['branch_id']);
        $this->assertSame('EXPC-00002', $secondCategory['code']);
        $this->assertSame(2, ExpenseCategory::withoutGlobalScopes()
            ->where('tenant_id', $this->tenant->id)
            ->whereIn('name', ['Main-only supplies', 'Second-only supplies'])
            ->count());
    }

    protected function postJournal(int $amount): void
    {
        $this->actingAs($this->user, 'user')->postJson('/api/v1/accounting/journal', [
            'business_date' => BusinessDayService::today(),
            'rows' => [
                ['account_code' => '6110', 'debit' => $amount],
                ['account_code' => '1110', 'credit' => $amount],
            ],
        ])->assertCreated();
    }

    protected function select(?Branch $branch): void
    {
        $this->assertTrue($this->user->setCurrentBranch($branch));
        $this->user->refresh();
    }
}
