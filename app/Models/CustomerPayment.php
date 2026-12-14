<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * Money received from a customer, always against their running balance.
 *
 * A tab is one number, not a pile of invoices, so a receipt has nothing to
 * allocate against — it simply brings the balance down, and anything received
 * past it is held as a deposit the restaurant still owes back in food.
 */
class CustomerPayment extends Model
{
    use BelongsToTenant;

    public const METHOD_CASH = 'cash';
    public const METHOD_BANK = 'bank';
    public const METHOD_CARD = 'card';
    public const METHOD_CHEQUE = 'cheque';
    public const METHOD_OTHER = 'other';

    public const METHODS = [
        self::METHOD_CASH, self::METHOD_BANK, self::METHOD_CARD,
        self::METHOD_CHEQUE, self::METHOD_OTHER,
    ];

    protected $fillable = [
        'tenant_id', 'branch_id', 'customer_id', 'number',
        'received_at', 'amount', 'method', 'reference', 'bank_name', 'cheque_number',
        'cheque_date', 'notes', 'reversed_at', 'reversed_by', 'reversal_reason', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'received_at' => 'date',
            'cheque_date' => 'date',
            'reversed_at' => 'datetime',
            'amount' => 'integer',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function ledgerRows(): MorphMany
    {
        return $this->morphMany(CustomerTransaction::class, 'source');
    }
}
