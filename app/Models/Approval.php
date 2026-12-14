<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Records a manager-authorised sensitive action (void, discount, price
 * override, reprint, transfer, ...) together with who requested it, which
 * manager approved it, and why.
 */
class Approval extends Model
{
    use BelongsToTenant;

    public const ACTION_VOID_LINE = 'void_line';
    public const ACTION_VOID_ORDER = 'void_order';
    public const ACTION_DISCOUNT = 'discount';
    public const ACTION_PRICE_OVERRIDE = 'price_override';
    public const ACTION_REPRINT = 'reprint';
    public const ACTION_TRANSFER = 'transfer';

    protected $fillable = [
        'tenant_id',
        'branch_id',
        'action',
        'requested_by',
        'approved_by',
        'reason',
        'approvable_type',
        'approvable_id',
        'metadata',
        'approved_at',
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'approved_at' => 'datetime',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function approvable(): MorphTo
    {
        return $this->morphTo();
    }
}
