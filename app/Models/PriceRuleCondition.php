<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One test a price rule must pass. All of a rule's conditions must hold for it
 * to apply, so they read as an AND list: "Tue–Thu, 15:00–18:00, dine-in only,
 * spend over Rs 1,500".
 *
 * A Ramadan override is expressed the same way — a rule carrying a date_range
 * condition and its own time_window, sitting at a higher priority than the
 * everyday rule it replaces.
 */
class PriceRuleCondition extends Model
{
    use BelongsToTenant;

    public const TYPE_DAY_OF_WEEK = 'day_of_week';
    public const TYPE_TIME_WINDOW = 'time_window';
    public const TYPE_DATE_RANGE = 'date_range';
    public const TYPE_ORDER_TYPE = 'order_type';
    public const TYPE_MIN_SPEND = 'min_spend';

    protected $fillable = ['tenant_id', 'price_rule_id', 'type', 'payload'];

    protected function casts(): array
    {
        return ['payload' => 'array'];
    }

    /** @return list<string> */
    public static function types(): array
    {
        return [
            self::TYPE_DAY_OF_WEEK,
            self::TYPE_TIME_WINDOW,
            self::TYPE_DATE_RANGE,
            self::TYPE_ORDER_TYPE,
            self::TYPE_MIN_SPEND,
        ];
    }

    public function priceRule(): BelongsTo
    {
        return $this->belongsTo(PriceRule::class);
    }
}
