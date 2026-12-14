<?php

namespace App\Services\Fiscal;

use App\Models\FiscalInvoice;
use App\Models\FiscalProfile;

/**
 * What a fiscal authority integration must provide. Keeping this an interface
 * means the queue job, the retry policy, the reconciliation report and the
 * receipt block are all written once and work for any authority — only the
 * transport and payload shape change per country/provider.
 */
interface FiscalDriver
{
    /**
     * Submit one invoice and return what the authority gave back.
     *
     * Implementations MUST throw on a transport or authority failure so the
     * queued job can retry; returning a result means the invoice is fiscalised.
     */
    public function submit(FiscalInvoice $fiscalInvoice, FiscalProfile $profile): FiscalResult;

    /** Human name shown in the UI. */
    public function name(): string;
}
