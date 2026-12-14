<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The purchase order — the only purchasing document anyone creates by hand.
 *
 *   draft ──confirm──> confirmed ──receive──> partially_received ──> received
 *     └──────────────────── cancel ───────────────────┘
 *
 * A draft is still being written and can be edited freely. Confirming commits
 * it: from then on the lines are what the supplier agreed to, so they are
 * frozen and stock can be received against them. Receiving is capped at what
 * was ordered — see PurchaseOrderLine::remainingBase().
 *
 * A PO never moves stock and never owes anyone money. Receiving does both.
 */
class PurchaseOrder extends Model
{
    use BelongsToTenant;

    public const STATUS_DRAFT = 'draft';
    public const STATUS_CONFIRMED = 'confirmed';
    public const STATUS_PARTIALLY_RECEIVED = 'partially_received';
    public const STATUS_RECEIVED = 'received';
    public const STATUS_CANCELLED = 'cancelled';

    /** Quantities are 4dp, so comparisons need a crumb of slack. */
    public const EPSILON = 0.0001;

    protected $fillable = [
        'tenant_id', 'branch_id', 'supplier_id', 'number', 'reference', 'status',
        'expected_at', 'notes', 'subtotal', 'tax_total', 'total',
        'confirmed_at', 'confirmed_by', 'completed_at',
        'cancelled_at', 'cancelled_by', 'cancel_reason', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'expected_at' => 'date',
            'confirmed_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'subtotal' => 'integer',
            'tax_total' => 'integer',
            'total' => 'integer',
        ];
    }

    /** @return array<string, string> */
    public static function statuses(): array
    {
        return [
            self::STATUS_DRAFT => 'Draft',
            self::STATUS_CONFIRMED => 'Confirmed',
            self::STATUS_PARTIALLY_RECEIVED => 'Partially received',
            self::STATUS_RECEIVED => 'Received',
            self::STATUS_CANCELLED => 'Cancelled',
        ];
    }

    /**
     * Lines may only be changed while the order is a draft. Once it is
     * confirmed the quantities are a commitment the supplier is working to,
     * and editing them would silently move the goalposts on a delivery that
     * may already be in a van.
     */
    public function isEditable(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    /** A draft with at least one line can be confirmed. */
    public function canConfirm(): bool
    {
        return $this->status === self::STATUS_DRAFT && $this->lines()->exists();
    }

    /** Stock can only be received against a committed, unfinished order. */
    public function canReceive(): bool
    {
        return in_array($this->status, [self::STATUS_CONFIRMED, self::STATUS_PARTIALLY_RECEIVED], true);
    }

    /** Nothing received yet, so there is nothing to unpick. */
    public function canCancel(): bool
    {
        return in_array($this->status, [self::STATUS_DRAFT, self::STATUS_CONFIRMED], true);
    }

    /** Only an untouched draft can be deleted outright. */
    public function canDelete(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    public function isOpen(): bool
    {
        return ! in_array($this->status, [self::STATUS_RECEIVED, self::STATUS_CANCELLED], true);
    }

    /** How far along the delivery is, 0-100, for the progress column. */
    public function receivedPercent(): int
    {
        $ordered = (float) $this->lines->sum('quantity_base');

        if ($ordered <= 0) {
            return 0;
        }

        $received = (float) $this->lines->sum('received_quantity_base');

        return (int) min(100, round(($received / $ordered) * 100));
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(PurchaseOrderLine::class);
    }

    public function goodsReceipts(): HasMany
    {
        return $this->hasMany(GoodsReceipt::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    public function scopeStatus($query, ?string $status)
    {
        return $status ? $query->where('status', $status) : $query;
    }

    /** Confirmed or part-received — the orders still waiting on a delivery. */
    public function scopeAwaitingDelivery($query)
    {
        return $query->whereIn('status', [self::STATUS_CONFIRMED, self::STATUS_PARTIALLY_RECEIVED]);
    }
}
