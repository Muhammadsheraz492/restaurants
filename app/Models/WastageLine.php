<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WastageLine extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'wastage_id', 'inventory_item_id', 'unit_id',
        'quantity', 'quantity_base', 'reason_code', 'reason', 'unit_cost', 'value',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:4',
            'quantity_base' => 'decimal:8',
            'unit_cost' => 'decimal:4',
            'value' => 'integer',
        ];
    }

    public function wastage(): BelongsTo
    {
        return $this->belongsTo(Wastage::class);
    }

    public function inventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }
}
