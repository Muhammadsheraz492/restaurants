<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockCountLine extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'stock_count_id', 'inventory_item_id', 'theoretical_base',
        'counted_base', 'variance_base', 'unit_cost', 'variance_value', 'note',
    ];

    protected function casts(): array
    {
        return [
            'theoretical_base' => 'decimal:8',
            'counted_base' => 'decimal:8',
            'variance_base' => 'decimal:8',
            'unit_cost' => 'decimal:4',
            'variance_value' => 'integer',
        ];
    }

    public function stockCount(): BelongsTo
    {
        return $this->belongsTo(StockCount::class);
    }

    public function inventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class);
    }
}
