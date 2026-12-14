<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One way an employee earns commission.
 *
 * An employee can hold several: a rider on Rs 50 a delivery, a waiter on 5% of
 * the drinks plus a bonus for beating a monthly target. Each rule is checked
 * when its event happens; what it pays becomes a row in the commission ledger.
 *
 *   delivery        every delivery that reaches the customer
 *   order           every order they served, when it is paid
 *   shift_sales     what they sold during a shift, credited at clock-out
 *   category_sales  what they sold from ONE menu category (needs category_id)
 *   monthly_target  paid once a period, when their sales beat target_amount
 *
 * `order`, `shift_sales`, `category_sales` and `monthly_target` all work out
 * who sold what from the order's waiter/cashier, so the employee must be
 * linked to a user account or they can never earn on them.
 */
class CommissionRule extends Model
{
    use BelongsToTenant;

    public const BASIS_DELIVERY = 'delivery';
    public const BASIS_ORDER = 'order';
    public const BASIS_SHIFT_SALES = 'shift_sales';
    public const BASIS_CATEGORY_SALES = 'category_sales';
    public const BASIS_MONTHLY_TARGET = 'monthly_target';

    public const RATE_PER_UNIT = 'per_unit';
    public const RATE_PERCENTAGE = 'percentage';

    protected $fillable = [
        'tenant_id', 'employee_id', 'basis', 'rate_type', 'rate',
        'category_id', 'target_amount', 'valid_from', 'valid_to',
        'is_active', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'rate' => 'integer',
            'target_amount' => 'integer',
            'valid_from' => 'date',
            'valid_to' => 'date',
            'is_active' => 'boolean',
        ];
    }

    /** @return array<string, string> */
    public static function basisOptions(): array
    {
        return [
            self::BASIS_DELIVERY => 'Per delivery',
            self::BASIS_ORDER => 'Per order',
            self::BASIS_SHIFT_SALES => 'Shift sales',
            self::BASIS_CATEGORY_SALES => 'Category sales',
            self::BASIS_MONTHLY_TARGET => 'Monthly target',
        ];
    }

    /** @return array<string, string> */
    public static function rateTypeOptions(): array
    {
        return [
            self::RATE_PER_UNIT => 'Flat amount',
            self::RATE_PERCENTAGE => 'Percentage of value',
        ];
    }

    /** Which bases are worked out from what the person sold, not from a delivery. */
    public static function salesBases(): array
    {
        return [self::BASIS_ORDER, self::BASIS_SHIFT_SALES, self::BASIS_CATEGORY_SALES, self::BASIS_MONTHLY_TARGET];
    }

    /** Active, and inside its dates on the day the money was earned. */
    public function scopeActiveOn(Builder $query, string $date): Builder
    {
        return $query->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('valid_from')->orWhereDate('valid_from', '<=', $date))
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhereDate('valid_to', '>=', $date));
    }

    public function appliesOn(string $date): bool
    {
        if (! $this->is_active) {
            return false;
        }

        $day = CarbonImmutable::parse($date);

        return (! $this->valid_from || $this->valid_from->lessThanOrEqualTo($day))
            && (! $this->valid_to || $this->valid_to->greaterThanOrEqualTo($day));
    }

    /** What this rule pays on a value — a flat amount, or a cut of it. */
    public function amountFor(int $value): int
    {
        if ($this->rate_type === self::RATE_PERCENTAGE) {
            return (int) round(max(0, $value) * (int) $this->rate / 100);
        }

        return max(0, (int) $this->rate);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }
}
