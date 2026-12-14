<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What one person gets of one component: a flat amount, or a percentage of
 * their base pay.
 *
 * The dates are what make a one-off work. A standing allowance has none and
 * applies to every run; a September bonus is valid 1–30 September and is
 * picked up by that run alone.
 */
class EmployeeSalaryComponent extends Model
{
    use BelongsToTenant;

    public const CALC_FIXED = 'fixed';
    public const CALC_PERCENTAGE = 'percentage';

    protected $fillable = [
        'tenant_id', 'branch_id', 'employee_id', 'salary_component_id', 'calc_type', 'value',
        'valid_from', 'valid_to', 'is_active', 'notes', 'assigned_by',
    ];

    protected function casts(): array
    {
        return [
            'value' => 'integer',
            'valid_from' => 'date',
            'valid_to' => 'date',
            'is_active' => 'boolean',
        ];
    }

    /** @return array<string, string> */
    public static function calcLabels(): array
    {
        return [
            self::CALC_FIXED => 'Fixed amount',
            self::CALC_PERCENTAGE => 'Percentage of base pay',
        ];
    }

    /**
     * Active, and overlapping the period being paid. An assignment that
     * started mid-period still counts — a bonus is for the month, not
     * pro-rated by the day.
     */
    public function scopeForPeriod(Builder $query, string $start, string $end): Builder
    {
        return $query->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('valid_from')->orWhereDate('valid_from', '<=', $end))
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhereDate('valid_to', '>=', $start));
    }

    /** What this is worth against a base pay figure. */
    public function amountOn(int $basePay): int
    {
        if ($this->calc_type === self::CALC_PERCENTAGE) {
            return (int) round(max(0, $basePay) * (int) $this->value / 100);
        }

        return max(0, (int) $this->value);
    }

    public function component(): BelongsTo
    {
        return $this->belongsTo(SalaryComponent::class, 'salary_component_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
