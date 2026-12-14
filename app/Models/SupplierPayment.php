<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * Money paid out to a supplier, always against their running balance.
 *
 * Buying is on credit and a supplier's position is one number, so there is no
 * invoice to allocate against — a payment simply brings the balance down, and
 * anything paid past it is held as an advance.
 */
class SupplierPayment extends Model
{
    use BelongsToTenant;

    public const METHOD_CASH = 'cash';
    public const METHOD_BANK = 'bank';
    public const METHOD_CHEQUE = 'cheque';
    public const METHOD_OTHER = 'other';

    public const METHODS = [self::METHOD_CASH, self::METHOD_BANK, self::METHOD_CHEQUE, self::METHOD_OTHER];

    protected $fillable = [
        'tenant_id', 'branch_id', 'supplier_id', 'number',
        'paid_at', 'amount', 'method', 'reference', 'bank_name', 'cheque_number',
        'cheque_date', 'notes', 'reversed_at', 'reversed_by', 'reversal_reason', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'paid_at' => 'date',
            'cheque_date' => 'date',
            'reversed_at' => 'datetime',
            'amount' => 'integer',
        ];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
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
        return $this->morphMany(SupplierTransaction::class, 'source');
    }
}
