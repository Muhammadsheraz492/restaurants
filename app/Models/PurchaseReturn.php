<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * Goods sent back to a supplier.
 *
 * The mirror of a delivery: stock leaves at the cost it came in at, and what
 * the supplier is owed comes down. A return belongs to the SUPPLIER rather
 * than to one delivery — the quantities are drawn out of the deliveries
 * oldest-first (FIFO), so the price and tax rate are always the ones the goods
 * actually arrived at.
 *
 * Lifecycle: a DRAFT holds intent only (nothing has moved); CONFIRMING is what
 * reverses the stock, credits the supplier's balance and posts the journal
 * entry. Confirmed returns are immutable, exactly as receipts are.
 */
class PurchaseReturn extends Model
{
    use BelongsToTenant;

    public const STATUS_DRAFT = 'draft';
    public const STATUS_CONFIRMED = 'confirmed';

    public const REASON_DAMAGED = 'damaged';
    public const REASON_EXPIRED = 'expired';
    public const REASON_WRONG_ITEM = 'wrong_item';
    public const REASON_SHORT_DELIVERY = 'short_delivery';
    public const REASON_QUALITY = 'quality';
    public const REASON_OTHER = 'other';

    protected $fillable = [
        'tenant_id', 'branch_id', 'supplier_id', 'number',
        'returned_at', 'business_date', 'status', 'reason', 'notes',
        'subtotal', 'tax_total', 'total', 'created_by',
        'confirmed_by', 'confirmed_at',
    ];

    protected function casts(): array
    {
        return [
            'returned_at' => 'date',
            'business_date' => 'date',
            'subtotal' => 'integer',
            'tax_total' => 'integer',
            'total' => 'integer',
            'confirmed_at' => 'datetime',
        ];
    }

    /** @return array<string, string> */
    public static function reasons(): array
    {
        return [
            self::REASON_DAMAGED => 'Damaged',
            self::REASON_EXPIRED => 'Expired or short-dated',
            self::REASON_WRONG_ITEM => 'Wrong item',
            self::REASON_SHORT_DELIVERY => 'Short delivery',
            self::REASON_QUALITY => 'Quality rejected',
            self::REASON_OTHER => 'Other',
        ];
    }

    public function isDraft(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    public function isConfirmed(): bool
    {
        return $this->status === self::STATUS_CONFIRMED;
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
        return $this->hasMany(PurchaseReturnLine::class);
    }

    public function movements(): MorphMany
    {
        return $this->morphMany(StockMovement::class, 'source');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }
}
