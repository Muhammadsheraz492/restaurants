<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One employee's pay for a period. Every figure is snapshotted — including the
 * name and pay type — so a later salary change never rewrites what was paid.
 */
class PayrollLine extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'payroll_run_id', 'employee_id', 'employee_name', 'pay_type',
        'salary_type', 'working_days', 'days_worked', 'days_absent', 'days_leave', 'days_off',
        'hours_worked', 'overtime_hours', 'base_pay', 'base_rate', 'hourly_rate', 'allowances',
        'overtime_pay', 'overtime_multiplier', 'commission_pay', 'earnings_total',
        'deductions_total', 'minimum_topup', 'gross_pay',
        'advance_recovered', 'deductions', 'net_pay', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'working_days' => 'decimal:2',
            'days_worked' => 'decimal:2',
            'days_absent' => 'decimal:2',
            'days_leave' => 'decimal:2',
            'days_off' => 'decimal:2',
            'hours_worked' => 'decimal:2',
            'overtime_hours' => 'decimal:2',
            'overtime_multiplier' => 'decimal:2',
            'base_pay' => 'integer',
            'base_rate' => 'integer',
            'hourly_rate' => 'integer',
            'commission_pay' => 'integer',
            'earnings_total' => 'integer',
            'deductions_total' => 'integer',
            'minimum_topup' => 'integer',
            'allowances' => 'integer',
            'overtime_pay' => 'integer',
            'gross_pay' => 'integer',
            'advance_recovered' => 'integer',
            'deductions' => 'integer',
            'net_pay' => 'integer',
        ];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(PayrollRun::class, 'payroll_run_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** The commission rows this payslip paid. */
    public function commissions(): HasMany
    {
        return $this->hasMany(Commission::class);
    }

    /** The earnings and deductions on this payslip, as they were at the time. */
    public function components(): HasMany
    {
        return $this->hasMany(PayrollLineComponent::class, 'payroll_line_id');
    }
}
