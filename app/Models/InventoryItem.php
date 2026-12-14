<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InventoryItem extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'category_id',
        'base_unit_id',
        'name',
        'sku',
        'track_expiry',
        'allow_negative',
        // Cost is the weighted average of what is actually on the shelf. It is
        // maintained by the system — seeded by opening stock and rolled forward
        // by every delivery — never typed on the item's own form.
        'cost_per_base_unit',
        'on_hand_base',
        'reorder_level_base',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'cost_per_base_unit' => 'decimal:4',
            'on_hand_base' => 'decimal:8',
            'reorder_level_base' => 'decimal:8',
            'track_expiry' => 'boolean',
            'allow_negative' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /**
     * Where this item stands: out of stock, low (at or below its reorder
     * level), or in stock. An item with no reorder level set can only ever be
     * "in" or "out" — it has not told us what low means.
     */
    public function stockStatus(): string
    {
        $onHand = (float) $this->on_hand_base;
        $reorder = (float) $this->reorder_level_base;

        if ($onHand <= 0) {
            return 'out_of_stock';
        }

        return $reorder > 0 && $onHand <= $reorder ? 'low_stock' : 'in_stock';
    }

    public function baseUnit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'base_unit_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function movements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }
}
