<?php

namespace App\Services;

use App\Models\CashMovement;
use App\Models\JournalEntry;
use App\Models\RegisterSession;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Records cash-drawer movements against an open register session. The ledger is
 * append-only: a movement can never be edited or deleted, and it can only be
 * added to a session that is still open (a closed session is immutable — a
 * correction is a new opposing row).
 */
class CashMovementService
{
    public function __construct(protected LedgerService $ledger)
    {
    }

    /**
     * Record one movement. `direction` (in/out) is derived from the type so the
     * ledger is self-describing and reports can sum it directly.
     */
    public function record(
        RegisterSession $session,
        string $type,
        int $amount,
        User $by,
        ?string $reasonCode = null,
        ?string $reason = null,
        ?string $attachment = null,
    ): CashMovement {
        if (! $session->isOpen()) {
            throw ValidationException::withMessages([
                'session' => 'Cannot add a cash movement to a closed session.',
            ]);
        }
        if (! in_array($type, CashMovement::types(), true)) {
            throw ValidationException::withMessages(['type' => 'Unknown cash movement type.']);
        }
        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => 'Amount must be greater than zero.']);
        }

        // Cash cannot leave a drawer that does not have it. A movement can
        // never be edited or deleted afterwards, so a typo here would stand.
        if (CashMovement::directionFor($type) === CashMovement::DIRECTION_OUT) {
            $available = app(RegisterSessionService::class)->expectedCash($session);

            if ($amount > $available) {
                throw ValidationException::withMessages([
                    'amount' => sprintf(
                        'The drawer should hold Rs %s, so Rs %s cannot be taken out of it.',
                        number_format($available / 100, 2),
                        number_format($amount / 100, 2),
                    ),
                ]);
            }
        }

        return DB::transaction(function () use ($session, $type, $amount, $by, $reasonCode, $reason, $attachment) {
            $movement = $session->movements()->create([
                'tenant_id' => $session->tenant_id,
                'branch_id' => $session->branch_id,
                'type' => $type,
                'direction' => CashMovement::directionFor($type),
                'amount' => $amount,
                'reason_code' => $reasonCode,
                'reason' => $reason,
                'attachment' => $attachment,
                'created_by' => $by->id,
            ]);

            $this->post($session, $movement, $by);

            return $movement;
        });
    }

    /** How each movement reads in the journal. */
    protected const LABELS = [
        CashMovement::TYPE_CASH_IN => 'Cash into drawer',
        CashMovement::TYPE_SAFE_DROP => 'Safe drop',
        CashMovement::TYPE_PAYOUT => 'Drawer pay-out',
        CashMovement::TYPE_PETTY_CASH_OUT => 'Petty cash spent',
        CashMovement::TYPE_REFUND => 'Cash refund from drawer',
    ];

    /**
     * The drawer's cash sits in Petty Cash while the session is live, so every
     * movement is booked against it the moment it happens: cash brought in
     * comes out of Cash in Hand, a safe drop goes back there, and a pay-out is
     * money spent. Without this the drawer and the books drift apart and
     * Petty Cash is left holding a residual after close.
     */
    protected function post(RegisterSession $session, CashMovement $movement, User $by): void
    {
        $amount = (int) $movement->amount;
        $label = trim((self::LABELS[$movement->type] ?? 'Cash movement').($movement->reason ? ' — '.$movement->reason : ''));

        [$debit, $credit, $entryType] = match ($movement->type) {
            CashMovement::TYPE_CASH_IN => [LedgerService::ACC_PETTY_CASH, LedgerService::ACC_CASH, JournalEntry::TYPE_GENERAL],
            CashMovement::TYPE_SAFE_DROP => [LedgerService::ACC_CASH, LedgerService::ACC_PETTY_CASH, JournalEntry::TYPE_GENERAL],
            CashMovement::TYPE_REFUND => [LedgerService::ACC_SALES_RETURNS, LedgerService::ACC_PETTY_CASH, JournalEntry::TYPE_GENERAL],
            // A pay-out or petty-cash spend is an expense paid from the drawer.
            default => [LedgerService::ACC_OPERATING_EXPENSE, LedgerService::ACC_PETTY_CASH, JournalEntry::TYPE_EXPENSE],
        };

        $this->ledger->post(
            [
                ['account_code' => $debit, 'debit' => $amount, 'description' => $label],
                ['account_code' => $credit, 'credit' => $amount, 'description' => $label],
            ],
            $session->business_date->toDateString(),
            $movement,
            $by->id,
            $session->branch_id,
            $entryType,
        );
    }
}
