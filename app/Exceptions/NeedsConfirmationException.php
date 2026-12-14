<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Something that is allowed, but only once a person has looked at it: a cash
 * payout beyond Cash in Hand, a supplier paid more than they are owed.
 *
 * Rendered as a 422 carrying `code`, the `confirm` field that says "yes, go
 * ahead", and any figures the screen should show (see bootstrap/app.php).
 * The SPA asks the question and resends with that field set to true — see
 * postCashPayout in resources/js/lib/http.js.
 */
class NeedsConfirmationException extends RuntimeException
{
    /** @param  array<string, mixed>  $details */
    public function __construct(
        string $message,
        public readonly string $reason,
        public readonly string $confirmField,
        public readonly array $details = [],
    ) {
        parent::__construct($message);
    }
}
