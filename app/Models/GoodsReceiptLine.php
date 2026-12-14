<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GoodsReceiptLine extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'goods_receipt_id', 'purchase_order_line_id', 'inventory_item_id',
        'unit_id', 'quantity', 'quantity_base', 'expiry_date', 'unit_price', 'line_total',
        'tax_rate', 'tax_amount', 'unit_cost_base', 'selling_price', 'returned_quantity_base',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:4',
            'quantity_base' => 'decimal:8',
            'returned_quantity_base' => 'decimal:8',
            'unit_cost_base' => 'decimal:4',
            'expiry_date' => 'date',
            'selling_price' => 'integer',
            'unit_price' => 'integer',
            'line_total' => 'integer',
            'tax_rate' => 'decimal:2',
            'tax_amount' => 'integer',
        ];
    }

    /**
     * How much of this delivery may still go back, in base units. This is the
     * ceiling PurchaseReturnService enforces — you cannot return more than
     * arrived, and you cannot return the same crate twice.
     */
    public function returnableBase(): float
    {
        return max(0.0, (float) $this->quantity_base - (float) $this->returned_quantity_base);
    }

    /** The same figure back in the line's own purchase unit, for the UI. */
    public function returnable(): float
    {
        $received = (float) $this->quantity_base;

        if ($received <= 0) {
            return 0.0;
        }

        return round($this->returnableBase() * ((float) $this->quantity / $received), 4);
    }

    public function isFullyReturned(): bool
    {
        return $this->returnableBase() <= PurchaseOrder::EPSILON;
    }

    public function goodsReceipt(): BelongsTo
    {
        return $this->belongsTo(GoodsReceipt::class);
    }

    public function purchaseOrderLine(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderLine::class);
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
