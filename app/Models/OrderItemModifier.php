<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderItemModifier extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'order_item_id',
        'modifier_id',
        'modifier_group_id',
        'name',
        'price_delta',
        'unit_cost',
        'quantity',
    ];
    public function lineQuantity(?OrderItem $item = null): int
    {
        $item ??= $this->orderItem;

        return (int) $this->quantity * max(1, (int) ($item?->quantity ?? 1));
    }

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class);
    }

    public function modifier(): BelongsTo
    {
        return $this->belongsTo(Modifier::class);
    }
}