<?php

namespace App\Jobs;

use App\Models\FiscalInvoice;
use App\Services\FiscalService;
use App\Support\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Submits one invoice to the fiscal authority, off the payment path (req Phase
 * 11: "sale completes and prints even when the API is down").
 *
 * Retries with a widening backoff — an authority outage is usually minutes, not
 * seconds — and a final failure leaves the row marked `failed` with its error,
 * where the daily reconciliation report will surface it. The sale is never
 * touched either way.
 */
class SubmitFiscalInvoice implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    /** Minutes-scale backoff: 30s, 2m, 5m, 15m. */
    public array $backoff = [30, 120, 300, 900];

    public function __construct(public int $fiscalInvoiceId, public int $tenantId)
    {
    }

    public function handle(FiscalService $fiscal, TenantContext $context): void
    {
        // A queued job has no request, so the tenant scope must be set by hand
        // or the lookup below would be unscoped.
        $context->set($this->tenantId);

        $record = FiscalInvoice::find($this->fiscalInvoiceId);

        if (! $record || $record->status === FiscalInvoice::STATUS_SUBMITTED) {
            return;
        }

        try {
            $fiscal->submit($record);
        } catch (Throwable $e) {
            $record->update(['last_error' => $e->getMessage()]);

            // Rethrow so Laravel applies the backoff and retries.
            throw $e;
        }
    }

    public function failed(Throwable $e): void
    {
        app(TenantContext::class)->set($this->tenantId);

        FiscalInvoice::find($this->fiscalInvoiceId)?->update([
            'status' => FiscalInvoice::STATUS_FAILED,
            'last_error' => $e->getMessage(),
        ]);
    }
}
