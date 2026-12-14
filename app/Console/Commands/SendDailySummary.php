<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\ReportSuiteService;
use App\Support\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * The owner's daily summary (req Phase 10): yesterday's trading in one place.
 *
 * Runs per tenant inside that tenant's context, because every model is
 * tenant-scoped and a scheduled command has no request to resolve one from.
 * The summary is written to the log by default; wiring it to mail or a channel
 * is a delivery choice that belongs with the tenant's own settings.
 */
class SendDailySummary extends Command
{
    protected $signature = 'summary:daily {--date= : Business date (defaults to yesterday)} {--tenant=}';

    protected $description = "Compile and send each tenant's daily trading summary";

    public function handle(ReportSuiteService $suite, TenantContext $context): int
    {
        $date = $this->option('date') ?: now()->subDay()->toDateString();

        $tenants = Tenant::query()
            ->when($this->option('tenant'), fn ($q, $id) => $q->whereKey($id))
            ->get();

        foreach ($tenants as $tenant) {
            $context->set($tenant->id);

            $filters = ['from' => $date, 'to' => $date, 'branch_id' => null];

            $pnl = $suite->run('pnl_summary', $filters);
            $labour = $suite->run('payroll_vs_sales', $filters);
            $mix = $suite->run('item_mix', $filters);

            $summary = [
                'tenant' => $tenant->name,
                'business_date' => $date,
                'net_sales' => $pnl['totals']['net_sales'] ?? 0,
                'gross_profit' => $pnl['totals']['gross_profit'] ?? 0,
                'net_profit' => $pnl['totals']['net_profit'] ?? 0,
                'payroll_pct' => $labour['totals']['payroll_pct'] ?? null,
                'top_item' => $mix['rows'][0]['item'] ?? null,
            ];

            Log::info('Daily summary', $summary);

            $this->line(sprintf(
                '%s [%s] net sales %s · net profit %s · payroll %s%%',
                $tenant->name,
                $date,
                number_format(($summary['net_sales'] ?? 0) / 100, 2),
                number_format(($summary['net_profit'] ?? 0) / 100, 2),
                $summary['payroll_pct'] ?? '—',
            ));
        }

        $this->info("Daily summary compiled for {$tenants->count()} tenant(s).");

        return self::SUCCESS;
    }
}
