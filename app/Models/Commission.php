<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One thing an employee earned commission on: a delivery, an order, or a
 * shift's sales. The rate is snapshotted, so changing a salary structure never
 * rewrites what was already earned. Rows are written by events only — nothing
 * here is entered by hand.
 *
 * A cancelled delivery or voided order soft-deletes its row — the history
 * stays, the money stops counting. A row already paid by a payroll run is
 * never touched.
 */
class Commission extends Model
{
    use BelongsToTenant, SoftDeletes;

    public const STATUS_PENDING = 'pending';
    public const STATUS_PAID = 'paid';

    public const BASIS_DELIVERY = 'delivery';
    public const BASIS_ORDER = 'order';
    public const BASIS_SHIFT_SALES = 'shift_sales';
    public const BASIS_CATEGORY_SALES = 'category_sales';
    public const BASIS_MONTHLY_TARGET = 'monthly_target';

    protected $fillable = [
        'tenant_id', 'branch_id', 'employee_id', 'salary_structure_id',
        'commission_rule_id', 'category_id', 'commissionable_type',
        'commissionable_id', 'basis', 'rate_type', 'rate_applied',
        'basis_amount', 'amount', 'period_date', 'status',
        'payroll_line_id', 'notes', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'period_date' => 'date',
            'rate_applied' => 'integer',
            'basis_amount' => 'integer',
            'amount' => 'integer',
        ];
    }

    /** @return array<string, string> */
    public static function basisLabels(): array
    {
        return [
            self::BASIS_DELIVERY => 'Per delivery',
            self::BASIS_ORDER => 'Per order',
            self::BASIS_SHIFT_SALES => 'Shift sales',
            self::BASIS_CATEGORY_SALES => 'Category sales',
            self::BASIS_MONTHLY_TARGET => 'Monthly target',
        ];
    }

    public function isPaid(): bool
    {
        return $this->status === self::STATUS_PAID;
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function commissionable(): MorphTo
    {
        return $this->morphTo();
    }

    /** The rule that earned it. Null once a rule has been deleted. */
    public function rule(): BelongsTo
    {
        return $this->belongsTo(CommissionRule::class, 'commission_rule_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function payrollLine(): BelongsTo
    {
        return $this->belongsTo(PayrollLine::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
