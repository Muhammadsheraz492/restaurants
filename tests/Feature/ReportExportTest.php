<?php

namespace Tests\Feature;

use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\User;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A CSV export opens in Excel as data: names that look like formulas stay
 * text, the file is UTF-8 with its BOM, and totals read like their columns.
 */
class ReportExportTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Export Restaurant',
            'slug' => 'report-export',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@report-export.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($tenant->id);
        $this->user = User::where('tenant_id', $tenant->id)->firstOrFail();

        $category = ExpenseCategory::create(['name' => '=HYPERLINK("http://x","click")', 'is_active' => true]);
        Expense::create([
            'expense_category_id' => $category->id,
            'number' => 'EXP-TEST-1',
            'business_date' => now()->toDateString(),
            'amount' => 123456,
            'payment_method' => 'bank',
            'created_by' => $this->user->id,
        ]);
    }

    protected function export(): string
    {
        $response = $this->actingAs($this->user, 'user')
            ->get('/api/v1/report-suite/expense_summary?export=csv&from='.now()->toDateString().'&to='.now()->toDateString());
        $response->assertOk();

        return $response->streamedContent();
    }

    public function test_a_name_that_looks_like_a_formula_stays_text(): void
    {
        $csv = $this->export();

        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringNotContainsString(',=HYPERLINK', $csv);
        $this->assertStringNotContainsString("\n=HYPERLINK", $csv);
    }

    public function test_money_totals_are_in_rupees_like_their_columns(): void
    {
        $csv = $this->export();

        // The row and the total both read 1234.56, not the raw paisa.
        $this->assertStringContainsString("total,1234.56", $csv);
        $this->assertStringNotContainsString('total,123456', $csv);
    }
}
