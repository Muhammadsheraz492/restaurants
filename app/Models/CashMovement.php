<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An append-only cash-drawer ledger entry for a register session. Never edited
 * once written — a correction is a new opposing row. `direction` records the
 * drawer effect so reports can sum the ledger directly.
 */
class CashMovement extends Model
{
    use BelongsToTenant;

    public const TYPE_PETTY_CASH_OUT = 'petty_cash_out';
    public const TYPE_PAYOUT = 'payout';
    public const TYPE_SAFE_DROP = 'safe_drop';
    public const TYPE_CASH_IN = 'cash_in';
    public const TYPE_REFUND = 'refund';

    public const DIRECTION_IN = 'in';
    public const DIRECTION_OUT = 'out';

    /** Drawer effect of each movement type. */
    public const DIRECTIONS = [
        self::TYPE_CASH_IN => self::DIRECTION_IN,
        self::TYPE_PETTY_CASH_OUT => self::DIRECTION_OUT,
        self::TYPE_PAYOUT => self::DIRECTION_OUT,
        self::TYPE_SAFE_DROP => self::DIRECTION_OUT,
        self::TYPE_REFUND => self::DIRECTION_OUT,
    ];

    protected $fillable = [
        'tenant_id',
        'branch_id',
        'register_session_id',
        'type',
        'direction',
        'amount',
        'reason_code',
        'reason',
        'attachment',
        'created_by',
    ];

    public function session(): BelongsTo
    {
        return $this->belongsTo(RegisterSession::class, 'register_session_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** All valid movement types. */
    public static function types(): array
    {
        return array_keys(self::DIRECTIONS);
    }

    /** The drawer direction ('in' | 'out') for a movement type. */
    public static function directionFor(string $type): string
    {
        return self::DIRECTIONS[$type] ?? self::DIRECTION_OUT;
    }

    /** Signed paisa: positive when it adds cash to the drawer, negative when it removes. */
    public function signedAmount(): int
    {
        return $this->direction === self::DIRECTION_IN ? (int) $this->amount : -(int) $this->amount;
    }
}
