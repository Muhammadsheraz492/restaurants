<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Money out that is neither stock nor payroll. When paid from the till it is
 * linked to a cash movement, so the drawer reconciles against it.
 */
class Expense extends Model
{
    use BelongsToTenant;

    /**
     * A credit expense is recorded but NOT paid: it is a draft that posts to
     * the ledger only when it is settled (ExpenseController::pay). The method
     * is swapped for the real one (cash/bank/cheque/other) at that point, so
     * `isUnpaid()` is simply "still credit".
     */
    public const METHOD_CREDIT = 'credit';

    public function isUnpaid(): bool
    {
        return $this->payment_method === self::METHOD_CREDIT;
    }

    public function isPaid(): bool
    {
        return ! $this->isUnpaid();
    }

    protected $fillable = [
        'tenant_id', 'branch_id', 'expense_category_id', 'number', 'business_date',
        'amount', 'paid_to', 'payment_method', 'reference', 'description',
        'cash_movement_id', 'created_by',
    ];

    protected function casts(): array
    {
        return ['business_date' => 'date', 'amount' => 'integer'];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class, 'expense_category_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
