<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * One line of a supplier's statement.
 *
 * Direction follows the accounts-payable convention, so these rows reconcile
 * against the Accounts Payable control account in journal_entries:
 *
 *   CREDIT -> the debt goes UP   (goods received, a bill, an opening balance)
 *   DEBIT  -> the debt goes DOWN (a payment, a return, a credit note)
 *
 * `balance_after` is the running "what we owe" once this row is applied, so a
 * statement prints without re-adding the whole history.
 */
class SupplierTransaction extends Model
{
    use BelongsToTenant;

    public const TYPE_DEBIT = 'debit';
    public const TYPE_CREDIT = 'credit';

    public const EVENT_GOODS_RECEIPT = 'goods_receipt';
    public const EVENT_BILL = 'bill';
    public const EVENT_PAYMENT = 'payment';
    public const EVENT_OPENING_BALANCE = 'opening_balance';
    public const EVENT_RETURN = 'return';
    public const EVENT_ADJUSTMENT = 'adjustment';

    protected $fillable = [
        'tenant_id', 'branch_id', 'supplier_id', 'purchase_order_id', 'type', 'event',
        'amount', 'balance_after', 'source_type', 'source_id', 'reference',
        'journal_reference', 'transaction_date', 'note', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'transaction_date' => 'date',
            'amount' => 'integer',
            'balance_after' => 'integer',
        ];
    }

    /** @return array<string, string> */
    public static function events(): array
    {
        return [
            self::EVENT_GOODS_RECEIPT => 'Goods received',
            self::EVENT_BILL => 'Bill',
            self::EVENT_PAYMENT => 'Payment',
            self::EVENT_OPENING_BALANCE => 'Opening balance',
            self::EVENT_RETURN => 'Return',
            self::EVENT_ADJUSTMENT => 'Adjustment',
        ];
    }

    /** How much this row moved the balance: +ve owes more, -ve owes less. */
    public function signedAmount(): int
    {
        return $this->type === self::TYPE_CREDIT ? (int) $this->amount : -(int) $this->amount;
    }

    /**
     * The supplier's position immediately BEFORE this row.
     *
     * The posting code needs it to split an amount between the payable and the
     * prepayment asset, and taking it from the row (rather than re-reading the
     * supplier) means it is the figure this row was actually written against,
     * even under concurrent writes.
     */
    public function balanceBefore(): int
    {
        return (int) $this->balance_after - $this->signedAmount();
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

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function source(): MorphTo
    {
        return $this->morphTo();
    }

    /** Statement order: oldest first, ties broken by insertion order. */
    public function scopeStatementOrder($query)
    {
        return $query->orderBy('transaction_date')->orderBy('id');
    }
}
