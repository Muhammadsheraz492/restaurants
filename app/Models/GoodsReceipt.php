<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * Goods physically arrived, always against a confirmed purchase order.
 *
 * Posting a receipt does three things at once: it writes positive `purchase`
 * movements into the stock ledger, rolls each item's weighted-average cost
 * forward, and raises what the supplier is owed. Buying is always on credit —
 * the money is settled later through supplier_payments.
 *
 * Receipts are immutable once created. A mistake is corrected with a stock
 * adjustment or a return, never by editing history.
 */
class GoodsReceipt extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'branch_id', 'supplier_id', 'purchase_order_id', 'number',
        'reference', 'received_at', 'business_date', 'notes',
        'subtotal', 'tax_total', 'total', 'due_date', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'received_at' => 'date',
            'business_date' => 'date',
            'due_date' => 'date',
            'subtotal' => 'integer',
            'tax_total' => 'integer',
            'total' => 'integer',
        ];
    }

    /**
     * Past its due date. Payments are made against the supplier's running
     * balance rather than this delivery, so "overdue" is about the age of the
     * debt, not about this document being unpaid.
     */
    public function isOverdue(): bool
    {
        return $this->due_date !== null && $this->due_date->isPast();
    }

    public function daysOverdue(): int
    {
        return $this->isOverdue() ? (int) $this->due_date->diffInDays(now()->startOfDay()) : 0;
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(GoodsReceiptLine::class);
    }

    public function movements(): MorphMany
    {
        return $this->morphMany(StockMovement::class, 'source');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
