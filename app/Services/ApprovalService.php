<?php

namespace App\Services;

use App\Models\Approval;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * The audit trail for sensitive till actions — voids, discounts, price
 * overrides, reprints and table transfers.
 *
 * This used to demand a manager's PIN before any of them (req Phase 3: "Manager
 * PIN + reason required for: void line, void order, manual discount, price
 * override, reprint"). The PIN was removed at the owner's instruction: who may
 * void or discount is now decided by the permission catalogue
 * (`pos.register.void_order`, `pos.register.discount`, `pos.history-all.void`,
 * `pos.register.price_override`, `pos.history.reprint`), so a second secret on
 * top of it only slowed the queue down without deciding anything the role had
 * not already decided.
 *
 * What remains — and what matters for "voids by cashier" and "discounts by
 * cashier" — is that every one of these actions still requires a REASON and
 * still lands in the approvals table with the user's name against it.
 */
class ApprovalService
{
    /**
     * Record a sensitive action against the user who took it.
     *
     * Throws a validation error when no reason is given: an unexplained void is
     * exactly the thing these reports exist to surface.
     */
    public function record(
        string $action,
        ?string $reason,
        User $actor,
        ?Model $subject = null,
        array $metadata = [],
    ): Approval {
        $reason = trim((string) $reason);

        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'A reason is required.']);
        }

        return Approval::create([
            'branch_id' => $actor->branch_id,
            'action' => $action,
            'requested_by' => $actor->id,
            // Without a PIN there is no second person in the loop. The actor's
            // own permission is the authorisation, so they are recorded as both
            // sides rather than leaving the column empty and breaking reports
            // that join on it.
            'approved_by' => $actor->id,
            'reason' => $reason,
            'approvable_type' => $subject?->getMorphClass(),
            // Kept as a string: an Order is keyed by UUID, an OrderItem by int.
            'approvable_id' => $subject !== null ? (string) $subject->getKey() : null,
            'metadata' => $metadata ?: null,
            'approved_at' => now(),
        ]);
    }
}
