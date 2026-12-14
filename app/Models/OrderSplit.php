<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One share of a split bill. `by_item` splits carry the lines they cover in
 * order_split_items; `evenly` splits are a straight fraction of the order total,
 * carved with Money::allocate so every paisa is accounted for.
 */
class OrderSplit extends Model
{
    use BelongsToTenant;

    public const METHOD_BY_ITEM = 'by_item';
    public const METHOD_EVENLY = 'evenly';

    public const STATUS_UNPAID = 'unpaid';
    public const STATUS_PAID = 'paid';

    protected $fillable = [
        'tenant_id', 'order_id', 'sequence', 'method', 'label',
        'amount', 'amount_paid', 'status', 'paid_at',
    ];

    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'amount' => 'integer',
            'amount_paid' => 'integer',
            'paid_at' => 'datetime',
        ];
    }

    public function outstanding(): int
    {
        return max(0, (int) $this->amount - (int) $this->amount_paid);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderSplitItem::class);
    }
}
