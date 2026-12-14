<?php

namespace App\Services\Fiscal;

use App\Models\FiscalInvoice;
use App\Models\FiscalProfile;

/**
 * The driver used when a tenant has no real integration yet: it issues a local,
 * clearly-marked reference so the whole pipeline (queue, receipt block,
 * reconciliation report) can be exercised end to end without pretending to be
 * the tax authority.
 *
 * A LOCAL- prefix makes it obvious on a receipt that this is not a real fiscal
 * number, so nobody mistakes a sandbox run for a filed invoice.
 */
class NullFiscalDriver implements FiscalDriver
{
    public function submit(FiscalInvoice $fiscalInvoice, FiscalProfile $profile): FiscalResult
    {
        $reference = 'LOCAL-'.str_pad((string) $fiscalInvoice->invoice_id, 8, '0', STR_PAD_LEFT);

        return new FiscalResult(
            fiscalNumber: $reference,
            qr: $reference,
            response: ['driver' => 'null', 'note' => 'No fiscal authority configured; issued locally.'],
        );
    }

    public function name(): string
    {
        return 'Local (no authority)';
    }
}
