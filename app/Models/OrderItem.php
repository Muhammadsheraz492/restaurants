<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OrderItem extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'order_id',
        'menu_item_id',
        'variant_id',
        'name',
        'unit_price',
        'list_unit_price',
        'tax_rate',
        'tax_inclusive',
        'unit_cost',
        'quantity',
        'line_discount',
        'line_total',
        'is_half_and_half',
        'notes',
        'is_voided',
        'void_reason',
        'voided_at',
        'fired_at',
        'fired_round',
        'price_rule_id',
        'discount_source',
        'combo_id',
        'combo_line_key',
    ];

    /**
     * What this line cost to make, add-ons included.
     *
     * `unit_cost` is the DISH's own cost per unit; an add-on carries its own
     * cost and its own absolute quantity on the modifier row, because an add-on
     * count no longer divides evenly across the dishes (2 fries, 1 coke). Any
     * report quoting margin must use this rather than `unit_cost x quantity`,
     * which would silently ignore every add-on.
     */
    /**
     * What this line gave away, in paisa.
     *
     * A price rule lowers unit_price instead of writing a discount, so its
     * giveaway is the gap from the menu price it was sold against. A manual
     * discount is the explicit line_discount. Lines sold before list_unit_price
     * existed report only what was written down.
     */
    public function giveaway(): int
    {
        $list = $this->list_unit_price;
        $ruleGiveaway = $list === null
            ? 0
            : max(0, ((int) $list - (int) $this->unit_price) * (int) $this->quantity);

        return $ruleGiveaway + (int) $this->line_discount;
    }

    public function costOfSale(): int
    {
        $this->loadMissing('modifiers');

        return (int) $this->unit_cost * (int) $this->quantity
            + (int) $this->modifiers->sum(fn ($m) => (int) $m->unit_cost * $m->lineQuantity($this));
    }

    protected function casts(): array
    {
        return [
            'tax_rate' => 'decimal:4',
            'tax_inclusive' => 'boolean',
            'is_half_and_half' => 'boolean',
            'is_voided' => 'boolean',
            'voided_at' => 'datetime',
            'fired_at' => 'datetime',
        ];
    }

    /** A line already sent to the kitchen is immutable — it is being cooked. */
    public function isFired(): bool
    {
        return $this->fired_at !== null;
    }

    /** Phase 8: the deal that priced this line, if any. */
    public function priceRule(): BelongsTo
    {
        return $this->belongsTo(PriceRule::class);
    }

    public function combo(): BelongsTo
    {
        return $this->belongsTo(Combo::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function modifiers(): HasMany
    {
        return $this->hasMany(OrderItemModifier::class);
    }

    public function halves(): HasMany
    {
        return $this->hasMany(OrderItemHalf::class);
    }

    public function menuItem(): BelongsTo
    {
        return $this->belongsTo(MenuItem::class);
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(MenuItemVariant::class, 'variant_id');
    }
}
