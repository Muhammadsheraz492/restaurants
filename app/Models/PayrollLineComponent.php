<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One earning or deduction as it appeared on a payslip.
 *
 * A copy, not a reference: the name and the amount are written down at the
 * time, so renaming a component — or deleting it — never changes what an old
 * payslip says was paid.
 */
class PayrollLineComponent extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'payroll_line_id', 'salary_component_id',
        'name', 'type', 'calc_type', 'value', 'amount',
    ];

    protected function casts(): array
    {
        return [
            'value' => 'integer',
            'amount' => 'integer',
        ];
    }

    public function isEarning(): bool
    {
        return $this->type === SalaryComponent::TYPE_EARNING;
    }

    public function line(): BelongsTo
    {
        return $this->belongsTo(PayrollLine::class, 'payroll_line_id');
    }
}
