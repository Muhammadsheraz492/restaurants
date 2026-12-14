<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One immutable row in the points ledger. Points are signed integers. */
class LoyaltyTransaction extends Model
{
    use BelongsToTenant;

    public const TYPE_EARN = 'earn';
    public const TYPE_REDEEM = 'redeem';
    public const TYPE_EXPIRE = 'expire';
    public const TYPE_ADJUST = 'adjust';
    public const TYPE_REVERSAL = 'reversal';

    protected $fillable = [
        'tenant_id', 'loyalty_account_id', 'order_id', 'type',
        'points', 'value', 'expires_at', 'note', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'points' => 'integer',
            'value' => 'integer',
            'expires_at' => 'date',
        ];
    }

    /** @return list<string> */
    public static function types(): array
    {
        return [self::TYPE_EARN, self::TYPE_REDEEM, self::TYPE_EXPIRE, self::TYPE_ADJUST, self::TYPE_REVERSAL];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(LoyaltyAccount::class, 'loyalty_account_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}