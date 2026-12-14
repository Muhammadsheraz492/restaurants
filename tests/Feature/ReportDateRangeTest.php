<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Every report answers a bad date range the same way: 422, never an empty or
 * silently different period that reads as "there were no sales".
 */
class ReportDateRangeTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    /** One report from each family. */
    protected const REPORTS = [
        '/api/v1/reports/daily-sales',
        '/api/v1/reports/sales-by-menu-item',
        '/api/v1/reports/menu-reports',
        '/api/v1/reports/customer-reports',
        '/api/v1/reports/purchase-reports',
        '/api/v1/reports/kitchen-tickets',
        '/api/v1/reports/operations/tables',
        '/api/v1/reports/recipe-reports',
        '/api/v1/accounting/reports/profit-loss',
        '/api/v1/accounting/reports/general-ledger',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Report Dates Restaurant',
            'slug' => 'report-dates',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@report-dates.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($tenant->id);
        $this->user = User::where('tenant_id', $tenant->id)->firstOrFail();
    }

    protected function report(string $uri, array $query)
    {
        return $this->actingAs($this->user, 'user')->getJson($uri.'?'.http_build_query($query));
    }

    public function test_an_inverted_range_is_refused_by_every_report(): void
    {
        foreach (self::REPORTS as $uri) {
            $this->report($uri, ['from' => '2026-09-20', 'to' => '2026-09-01'])
                ->assertStatus(422)
                ->assertJsonValidationErrors('to');
        }
    }

    public function test_a_date_that_is_not_a_date_is_refused(): void
    {
        foreach (self::REPORTS as $uri) {
            $this->report($uri, ['from' => 'yesterday-ish', 'to' => '2026-09-01'])
                ->assertStatus(422)
                ->assertJsonValidationErrors('from');
        }
    }

    public function test_a_sensible_range_or_none_at_all_still_answers(): void
    {
        foreach (self::REPORTS as $uri) {
            $this->report($uri, ['from' => '2026-09-01', 'to' => '2026-09-20'])->assertOk();
            $this->report($uri, [])->assertOk();
            // An end date alone is fine too.
            $this->report($uri, ['to' => '2026-09-20'])->assertOk();
        }
    }
}
