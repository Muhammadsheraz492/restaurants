<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One BATCH of an inventory item: what arrived together, at what cost, and
 * when it goes off.
 *
 * A single on-hand number cannot say what this delivery cost or what is about
 * to expire, so stock is held per layer instead. Layers are consumed FEFO —
 * earliest expiry first, then oldest arrival — which is how a kitchen actually
 * works through a store.
 *
 * Written only through StockMovementService, which keeps the sum of these rows
 * equal to the item's cached `on_hand_base`.
 */
class Stock extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'branch_id',
        'inventory_item_id',
        'batch_number',
        'expiry_date',
        'quantity_base',
        'unit_cost',
        'selling_price',
        'total_cost',
        'received_at',
        'source_type',
        'source_id',
    ];

    protected function casts(): array
    {
        return [
            'expiry_date' => 'date',
            'quantity_base' => 'decimal:8',
            'unit_cost' => 'decimal:4',
            'selling_price' => 'integer',
            'total_cost' => 'integer',
            'received_at' => 'datetime',
        ];
    }

    public function inventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function movements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }

    /** Layers with something left on them. */
    public function scopeAvailable(Builder $query): Builder
    {
        return $query->where('quantity_base', '>', 0);
    }

    /**
     * First-expired, first-out. A layer with no expiry has no urgency, so it
     * sorts after everything dated — otherwise undated stock would be eaten
     * first and the short-dated goods would sit there until they were bin.
     */
    public function scopeFefo(Builder $query): Builder
    {
        return $query
            ->orderByRaw('expiry_date IS NULL')
            ->orderBy('expiry_date')
            ->orderBy('received_at')
            ->orderBy('id');
    }

    public function isExpired(): bool
    {
        return $this->expiry_date !== null && $this->expiry_date->isPast();
    }

    /** Days until this layer goes off; null when it has no date. */
    public function daysToExpiry(): ?int
    {
        return $this->expiry_date === null
            ? null
            : (int) now()->startOfDay()->diffInDays($this->expiry_date->startOfDay(), false);
    }

    /** What this layer is worth right now, in whole paisa. */
    public function value(): int
    {
        return (int) round((float) $this->quantity_base * (float) $this->unit_cost);
    }
}
