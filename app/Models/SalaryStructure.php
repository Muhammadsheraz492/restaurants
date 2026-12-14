<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What someone is paid. Effective-dated: a raise is a NEW row, so re-running an
 * old payroll period still uses the rate that applied back then.
 *
 * Two independent choices:
 *  - pay_type (monthly / daily / hourly): what base_amount is per, and the
 *    payroll cycle.
 *  - salary_type (fixed / hybrid / commission): whether there is base pay,
 *    commission, or both. One field — no boolean plus toggle.
 *
 *   salary_type  base_amount        commission rules
 *   fixed        required, > 0      none
 *   hybrid       required, > 0      at least one
 *   commission   forced to 0        at least one (+ optional minimum_guaranteed)
 *
 * Money is whole paisa.
 *
 * WHAT earns commission is not here: an employee holds a list of
 * CommissionRule rows, so one person can earn per delivery AND a cut of the
 * drinks. This field only decides whether they earn commission at all.
 *
 *   gross = base (monthly flat, or daily/hourly × units worked)
 *         + commission earned in the period (from the ledger)
 *   commission-only: gross never below minimum_guaranteed.
 */
class SalaryStructure extends Model
{
    use BelongsToTenant;

    public const PAY_MONTHLY = 'monthly';
    public const PAY_DAILY = 'daily';
    public const PAY_HOURLY = 'hourly';

    public const SALARY_FIXED = 'fixed';
    public const SALARY_HYBRID = 'hybrid';
    public const SALARY_COMMISSION = 'commission';

    /** @deprecated Use CommissionRule::RATE_PER_UNIT — kept for old payslips. */
    public const COMMISSION_PER_UNIT = 'per_unit';
    /** @deprecated Use CommissionRule::RATE_PERCENTAGE — kept for old payslips. */
    public const COMMISSION_PERCENTAGE = 'percentage';

    protected $fillable = [
        'tenant_id', 'employee_id', 'pay_type', 'salary_type', 'base_amount',
        'minimum_guaranteed', 'bank_name', 'account_number', 'account_title',
        'effective_from', 'effective_to',
    ];

    protected $attributes = [
        'salary_type' => self::SALARY_FIXED,
    ];

    protected function casts(): array
    {
        return [
            'base_amount' => 'integer',
            'minimum_guaranteed' => 'integer',
            'effective_from' => 'date',
            'effective_to' => 'date',
        ];
    }

    /** @return array<string, string> */
    public static function payTypeOptions(): array
    {
        return [
            self::PAY_MONTHLY => 'Monthly',
            self::PAY_DAILY => 'Daily',
            self::PAY_HOURLY => 'Hourly',
        ];
    }

    /** @return array<string, string> */
    public static function salaryTypeOptions(): array
    {
        return [
            self::SALARY_FIXED => 'Fixed salary',
            self::SALARY_HYBRID => 'Base + Commission',
            self::SALARY_COMMISSION => 'Commission only',
        ];
    }

    public function isHybrid(): bool
    {
        return $this->salary_type === self::SALARY_HYBRID;
    }

    public function isPureCommission(): bool
    {
        return $this->salary_type === self::SALARY_COMMISSION;
    }

    public function isCommissionBased(): bool
    {
        return in_array($this->salary_type, [self::SALARY_HYBRID, self::SALARY_COMMISSION], true);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** What this person earns commission on. Lives on the employee, not the rate. */
    public function commissionRules(): HasMany
    {
        return $this->hasMany(CommissionRule::class, 'employee_id', 'employee_id');
    }
}
