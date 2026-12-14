<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A PO line is entered in a PURCHASE unit (2 bags, 24 pcs) and stored alongside
 * its base-unit equivalent, so receiving and stock maths never re-derive it.
 */
class PurchaseOrderLine extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'purchase_order_id', 'inventory_item_id', 'unit_id',
        'quantity', 'quantity_base', 'expiry_date', 'unit_price', 'line_total',
        'tax_rate', 'tax_amount', 'received_quantity_base',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:4',
            'quantity_base' => 'decimal:8',
            'received_quantity_base' => 'decimal:8',
            'expiry_date' => 'date',
            'unit_price' => 'integer',
            'line_total' => 'integer',
            'tax_rate' => 'decimal:2',
            'tax_amount' => 'integer',
        ];
    }

    /**
     * What may still be received on this line, in base units. Never negative.
     * This is the ceiling the goods-receipt service enforces: you cannot
     * receive more than was ordered.
     */
    public function remainingBase(): float
    {
        return max(0.0, (float) $this->quantity_base - (float) $this->received_quantity_base);
    }

    /** The same figure back in the line's own purchase unit, for the UI. */
    public function remaining(): float
    {
        $ordered = (float) $this->quantity_base;

        if ($ordered <= 0) {
            return 0.0;
        }

        // Scale rather than re-convert: the line already stores both figures,
        // and the ratio between them is the conversion factor.
        return round($this->remainingBase() * ((float) $this->quantity / $ordered), 4);
    }

    public function isFullyReceived(): bool
    {
        return $this->remainingBase() <= PurchaseOrder::EPSILON;
    }

    /** Gross for this line — what the supplier is owed once it arrives. */
    public function grossTotal(): int
    {
        return (int) $this->line_total + (int) $this->tax_amount;
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    public function inventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    /** The most recent delivery cost for this ordered line, if it has arrived. */
    public function latestGoodsReceiptLine(): HasOne
    {
        return $this->hasOne(GoodsReceiptLine::class)->latestOfMany();
    }

    /** Show the latest actual delivery cost, falling back to the ordered cost. */
    public function currentUnitPrice(): int
    {
        return (int) ($this->latestGoodsReceiptLine?->unit_price ?? $this->unit_price);
    }

    public function currentLineTotal(): int
    {
        return (int) round((float) $this->quantity * $this->currentUnitPrice());
    }

    public function currentTaxAmount(): int
    {
        return (int) round($this->currentLineTotal() * (float) $this->tax_rate / 100);
    }

    public function currentGrossTotal(): int
    {
        return $this->currentLineTotal() + $this->currentTaxAmount();
    }
}
