<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderSplitItem extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'order_split_id', 'order_item_id', 'amount'];

    protected function casts(): array
    {
        return ['amount' => 'integer'];
    }

    public function split(): BelongsTo
    {
        return $this->belongsTo(OrderSplit::class, 'order_split_id');
    }

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class);
    }
}
