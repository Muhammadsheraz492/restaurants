<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One item going back to the supplier, priced and taxed exactly as it was
 * delivered — the figures are copied from the goods-receipt line rather than
 * keyed, so a return can never credit us at a price the supplier never charged.
 */
class PurchaseReturnLine extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'purchase_return_id', 'goods_receipt_line_id', 'inventory_item_id',
        'unit_id', 'quantity', 'quantity_base', 'unit_price', 'line_total',
        'tax_rate', 'tax_amount', 'unit_cost_base',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:4',
            'quantity_base' => 'decimal:8',
            'unit_cost_base' => 'decimal:4',
            'unit_price' => 'integer',
            'line_total' => 'integer',
            'tax_rate' => 'decimal:2',
            'tax_amount' => 'integer',
        ];
    }

    /** Gross for this line — what comes off the supplier's balance. */
    public function grossTotal(): int
    {
        return (int) $this->line_total + (int) $this->tax_amount;
    }

    public function purchaseReturn(): BelongsTo
    {
        return $this->belongsTo(PurchaseReturn::class);
    }

    public function goodsReceiptLine(): BelongsTo
    {
        return $this->belongsTo(GoodsReceiptLine::class);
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
