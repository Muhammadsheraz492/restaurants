<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A deal: happy hour, a category discount, a promo price. `scope` + target say
 * WHAT it touches; its conditions say WHEN it applies (req Phase 8).
 *
 * Rules are evaluated at line-add and the resulting price is snapshotted onto
 * the order line, so a bill never changes under the guest when the clock rolls
 * past the end of happy hour.
 */
class PriceRule extends Model
{
    use BelongsToTenant;

    public const SCOPE_ITEM = 'item';
    public const SCOPE_ORDER = 'order';

    public const TYPE_PERCENT = 'percent';
    public const TYPE_AMOUNT = 'amount';
    public const TYPE_FIXED_PRICE = 'fixed_price';

    public const TARGET_CATEGORY = 'category';
    public const TARGET_MENU_ITEM = 'menu_item';

    protected $fillable = [
        'tenant_id', 'name', 'code', 'description', 'scope',
        'target_type', 'target_id', 'discount_type', 'discount_value',
        'priority', 'stackable', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'target_id' => 'integer',
            'discount_value' => 'decimal:2',
            'priority' => 'integer',
            'stackable' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /** @return list<string> */
    public static function discountTypes(): array
    {
        return [self::TYPE_PERCENT, self::TYPE_AMOUNT, self::TYPE_FIXED_PRICE];
    }

    public function conditions(): HasMany
    {
        return $this->hasMany(PriceRuleCondition::class);
    }

    /**
     * Apply this rule to a unit price, returning the discounted price in paisa
     * (never below zero). A fixed price replaces the price outright.
     */
    public function applyTo(int $unitPrice): int
    {
        $value = (float) $this->discount_value;

        return match ($this->discount_type) {
            self::TYPE_PERCENT => max(0, (int) round($unitPrice * (1 - $value / 100))),
            self::TYPE_AMOUNT => max(0, $unitPrice - (int) round($value)),
            self::TYPE_FIXED_PRICE => max(0, (int) round($value)),
            default => $unitPrice,
        };
    }
}
