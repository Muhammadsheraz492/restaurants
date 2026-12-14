<?php

namespace App\Services\Fiscal;

/**
 * What came back from the authority: the number to print, the QR payload, and
 * the raw response kept for reconciliation.
 */
class FiscalResult
{
    public function __construct(
        public readonly string $fiscalNumber,
        public readonly ?string $qr = null,
        public readonly array $response = [],
    ) {
    }
}
