<?php

namespace App\Services\Fiscal;

use App\Models\FiscalInvoice;
use App\Models\FiscalProfile;
use RuntimeException;

/**
 * FBR (Pakistan) integration.
 *
 * ⚠️ NOT IMPLEMENTED ON PURPOSE. req.md says: "Ask me for the current API spec
 * before building." Everything around this class is finished and tested — the
 * pending record, the queued job with retry, the backoff, the receipt block and
 * the daily reconciliation report — so wiring FBR up means filling in exactly
 * two things here:
 *
 *   1. buildPayload(): the request body FBR expects for one invoice.
 *   2. submit():       the HTTP call, and mapping the response onto FiscalResult
 *                      (invoice number + QR payload).
 *
 * Until then this driver throws, which the job treats as a normal failure: the
 * sale still completes and prints, and the fiscal_invoices row stays pending or
 * failed for the reconciliation report to surface. Nothing is lost.
 */
class FbrFiscalDriver implements FiscalDriver
{
    public function submit(FiscalInvoice $fiscalInvoice, FiscalProfile $profile): FiscalResult
    {
        throw new RuntimeException(
            'FBR driver is not configured yet — the current API spec is needed to implement it.'
        );
    }

    public function name(): string
    {
        return 'FBR (Pakistan)';
    }
}
