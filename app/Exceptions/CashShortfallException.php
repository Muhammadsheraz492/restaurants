<?php

namespace App\Exceptions;

/**
 * A cash payout larger than what Cash in Hand holds. Rendered as a 422 with
 * `code: cash_shortfall`, so a screen can show the balance and ask "pay
 * anyway?" — resending with `confirm_overdraw: true`.
 */
class CashShortfallException extends NeedsConfirmationException
{
    public function __construct(public readonly int $amount, public readonly int $balance)
    {
        parent::__construct(sprintf(
            'Cash in Hand holds Rs %s, which does not cover this Rs %s cash payment. Record the cash first, pay another way, or confirm to pay anyway.',
            number_format($balance / 100, 2),
            number_format($amount / 100, 2),
            ),
            'cash_shortfall',
            'confirm_overdraw',
            ['cash_balance' => $balance, 'amount' => $amount],
        );
    }
}