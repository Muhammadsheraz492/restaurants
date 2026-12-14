<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReportDocumentPdfTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Report Document Restaurant',
            'slug' => 'report-document-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@report-document.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);
        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
    }

    /** @return array<string, mixed> */
    protected function document(array $rows): array
    {
        return [
            'title' => 'Balance sheet',
            'description' => 'What the restaurant owns, and what it is funded by',
            'kicker' => 'Accounting report',
            'filters' => [['label' => 'As of', 'value' => '06 Oct 2026']],
            'sections' => [[
                'title' => 'Balance sheet',
                'meta' => count($rows).' rows',
                'summary' => [['label' => 'Total Assets', 'value' => 'Rs 5,000,005,079,096.08', 'sub' => '']],
                'columns' => [
                    ['label' => 'Account', 'numeric' => false, 'width' => 70],
                    ['label' => 'Amount', 'numeric' => true, 'width' => 30],
                ],
                'rows' => $rows,
            ]],
        ];
    }

    public function test_a_report_screen_downloads_as_a_pdf(): void
    {
        $response = $this->actingAs($this->user, 'user')->postJson('/api/v1/reports/document-pdf', $this->document([
            ['type' => 'group', 'cells' => [['text' => 'Assets', 'colspan' => 2]]],
            ['type' => 'row', 'cells' => [['text' => 'Cash', 'colspan' => 1], ['text' => 'Rs 1,000.00', 'colspan' => 1]]],
            ['type' => 'grand', 'cells' => [['text' => 'Total assets', 'colspan' => 1], ['text' => 'Rs 1,000.00', 'colspan' => 1]]],
        ]));

        $response->assertOk();
        $response->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $response->getContent());
    }

    public function test_an_unknown_row_type_is_rejected(): void
    {
        $this->actingAs($this->user, 'user')->postJson('/api/v1/reports/document-pdf', $this->document([
            ['type' => 'script', 'cells' => [['text' => 'x', 'colspan' => 1]]],
        ]))->assertUnprocessable();
    }
}
