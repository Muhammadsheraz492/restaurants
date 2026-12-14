<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * One line of a customer's statement.
 *
 * Direction follows the accounts-RECEIVABLE convention — the mirror of the
 * supplier ledger's — so these rows reconcile against the debit-normal
 * Accounts Receivable control account in journal_entries:
 *
 *   DEBIT  -> the debt goes UP   (a sale on account, an opening balance)
 *   CREDIT -> the debt goes DOWN (a receipt, a refund, a write-off)
 *
 * `balance_after` is the running "what they owe" once this row is applied, so
 * a statement prints without re-adding the whole history.
 */
class CustomerTransaction extends Model
{
    use BelongsToTenant;

    public const TYPE_DEBIT = 'debit';
    public const TYPE_CREDIT = 'credit';

    public const EVENT_SALE = 'sale';
    public const EVENT_PAYMENT = 'payment';
    public const EVENT_OPENING_BALANCE = 'opening_balance';
    public const EVENT_REFUND = 'refund';
    public const EVENT_WRITE_OFF = 'write_off';
    public const EVENT_ADJUSTMENT = 'adjustment';

    protected $fillable = [
        'tenant_id', 'branch_id', 'customer_id', 'order_id', 'type', 'event',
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
            self::EVENT_SALE => 'Sale',
            self::EVENT_PAYMENT => 'Payment',
            self::EVENT_OPENING_BALANCE => 'Opening balance',
            self::EVENT_REFUND => 'Refund',
            self::EVENT_WRITE_OFF => 'Write-off',
            self::EVENT_ADJUSTMENT => 'Adjustment',
        ];
    }

    /** How much this row moved the balance: +ve owes more, -ve owes less. */
    public function signedAmount(): int
    {
        return $this->type === self::TYPE_DEBIT ? (int) $this->amount : -(int) $this->amount;
    }

    /**
     * The customer's position immediately BEFORE this row.
     *
     * The posting code needs it to split a receipt between the receivable and
     * the deposit liability, and taking it from the row (rather than re-reading
     * the customer) means it is the figure this row was actually written
     * against, even under concurrent writes.
     */
    public function balanceBefore(): int
    {
        return (int) $this->balance_after - $this->signedAmount();
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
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