<?php

namespace App\Console\Commands;

use App\Models\FiscalInvoice;
use App\Models\PrintJob;
use App\Models\Tenant;
use App\Support\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Printer, queue and fiscal failure alerts (req Phase 11 hardening).
 *
 * These are the three silent failures in this system: a printer that stopped
 * accepting jobs, a queue worker that died leaving jobs to pile up, and fiscal
 * submissions that never went through. None of them interrupt a sale — which is
 * exactly why nobody notices until someone goes looking. This is the looking.
 */
class CheckSystemHealth extends Command
{
    protected $signature = 'health:check {--minutes=30 : How far back to look for stuck work}';

    protected $description = 'Alert on failed print jobs, a stalled queue, and unfiled fiscal invoices';

    public function handle(TenantContext $context): int
    {
        $since = now()->subMinutes((int) $this->option('minutes'));
        $alerts = [];

        // A stalled queue is global, not per tenant.
        $failedJobs = DB::table('failed_jobs')->where('failed_at', '>=', $since)->count();
        $pendingJobs = DB::table('jobs')->where('created_at', '<=', $since->timestamp)->count();

        if ($failedJobs > 0) {
            $alerts[] = "{$failedJobs} queued job(s) failed in the last ".$this->option('minutes').' minutes';
        }

        if ($pendingJobs > 0) {
            $alerts[] = "{$pendingJobs} job(s) have been waiting more than ".$this->option('minutes').
                ' minutes — is a queue worker running?';
        }

        foreach (Tenant::all() as $tenant) {
            $context->set($tenant->id);

            $failedPrints = PrintJob::where('status', PrintJob::STATUS_FAILED)
                ->where('updated_at', '>=', $since)
                ->count();

            if ($failedPrints > 0) {
                $alerts[] = "[{$tenant->name}] {$failedPrints} print job(s) failed — check the printer.";
            }

            $stuckFiscal = FiscalInvoice::whereIn('status', [FiscalInvoice::STATUS_PENDING, FiscalInvoice::STATUS_FAILED])
                ->where('created_at', '<=', $since)
                ->count();

            if ($stuckFiscal > 0) {
                $alerts[] = "[{$tenant->name}] {$stuckFiscal} invoice(s) not filed with the authority.";
            }
        }

        if ($alerts === []) {
            $this->info('All clear — printing, queue and fiscal submissions are healthy.');

            return self::SUCCESS;
        }

        foreach ($alerts as $alert) {
            $this->warn($alert);
            Log::warning('[health] '.$alert);
        }

        // Non-zero so a scheduler or monitor can act on it.
        return self::FAILURE;
    }
}
