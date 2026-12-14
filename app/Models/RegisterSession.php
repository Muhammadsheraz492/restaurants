<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A cashier's till session, run as a two-person handshake:
 *
 *   PENDING         a manager opened this drawer for the cashier with a float
 *   OPEN            the cashier counted the float and started the shift
 *   AWAITING_CLOSE  the cashier declared a blind end-of-day count
 *   CLOSED          a manager verified the cash and closed it; immutable
 *
 * Orders may only be rung against an OPEN session. Expected cash is never
 * exposed to the cashier — they declare what they counted, and only the manager
 * doing the close sees expected and the variance.
 */
class RegisterSession extends Model
{
    use BelongsToTenant;

    /** Opened by a manager, waiting for the cashier to verify the float. */
    public const STATUS_PENDING = 'pending';

    /** Float verified; the cashier can sell. */
    public const STATUS_OPEN = 'open';

    /** Cashier has declared their count; waiting on a manager to close. */
    public const STATUS_AWAITING_CLOSE = 'awaiting_close';

    /** Reconciled and locked. */
    public const STATUS_CLOSED = 'closed';

    /** @return array<int, string> */
    public static function statuses(): array
    {
        return [self::STATUS_PENDING, self::STATUS_OPEN, self::STATUS_AWAITING_CLOSE, self::STATUS_CLOSED];
    }

    protected $fillable = [
        'tenant_id',
        'branch_id',
        'source_account_id',
        'terminal',
        'cashier_id',
        'opened_by',
        'business_date',
        'status',
        'opening_float',
        'counted_float',
        'float_variance',
        'declared_cash',
        'expected_cash',
        'counted_cash',
        'variance',
        'opening_journal_reference',
        'closing_journal_reference',
        'opened_at',
        'verified_at',
        'declared_at',
        'closed_at',
        'closed_by',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'business_date' => 'date',
            'opened_at' => 'datetime',
            'verified_at' => 'datetime',
            'declared_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    /** Waiting on the cashier to count the float a manager put in. */
    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    /** Waiting on a manager to verify the declared cash and close. */
    public function isAwaitingClose(): bool
    {
        return $this->status === self::STATUS_AWAITING_CLOSE;
    }

    /** Still in play — not yet reconciled and locked. */
    public function isLive(): bool
    {
        return $this->status !== self::STATUS_CLOSED;
    }

    /** The manager who opened this drawer for the cashier. */
    public function opener(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by');
    }

    public function cashier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cashier_id');
    }

    /** The user who closed the session (may differ from the opener). */
    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** Optional Cash/Bank account that funded this petty-cash advance. */
    public function sourceAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'source_account_id');
    }

    public function movements(): HasMany
    {
        return $this->hasMany(CashMovement::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function isOpen(): bool
    {
        return $this->status === self::STATUS_OPEN;
    }
}
