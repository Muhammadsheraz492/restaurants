<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Order extends Model
{
    use BelongsToTenant, HasUuids;

    public const TYPE_DINE_IN = 'dine_in';
    public const TYPE_TAKEAWAY = 'takeaway';
    public const TYPE_DELIVERY = 'delivery';
    public const TYPE_SELF_ORDER = 'self_order';
    /** Pushed in by a delivery aggregator (Phase 11). */
    public const TYPE_AGGREGATOR = 'aggregator';
    public const DISPATCHED_TYPES = [self::TYPE_TAKEAWAY, self::TYPE_DINE_IN, self::TYPE_DELIVERY];
    public const PAY_LATER_TYPES = [self::TYPE_DINE_IN, self::TYPE_DELIVERY];

    public const STATUS_OPEN = 'open';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_VOIDED = 'voided';

    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'tenant_id',
        'branch_id',
        'order_number',
        'order_type',
        'status',
        'confirmed_at',
        'table_label',
        'dining_table_id',
        'table_session_id',
        'waiter_id',
        'customer_id',
        'customer_address_id',
        'aggregator_id',
        'external_reference',
        'customer_name',
        'customer_phone',
        'delivery_address',
        'cashier_id',
        'register_session_id',
        'subtotal',
        'discount_total',
        'tax_total',
        'rounding_adjustment',
        'delivery_fee',
        'delivery_zone_id',
        'total',
        'discount_type',
        'discount_value',
        'discount_reason',
        'price_rule_id',
        'notes',
        'completed_at',
        'handed_over_at',
        'stock_deducted_at',
        'voided_at',
        'void_reason',
    ];

    protected function casts(): array
    {
        return [
            'confirmed_at' => 'datetime',
            'completed_at' => 'datetime',
            'handed_over_at' => 'datetime',
            'stock_deducted_at' => 'datetime',
            'voided_at' => 'datetime',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /** Only the lines that still count toward the bill. */
    public function activeItems(): HasMany
    {
        return $this->items()->where('is_voided', false);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(PaymentRefund::class);
    }

    public function kitchenTickets(): HasMany
    {
        return $this->hasMany(KitchenTicket::class);
    }

    public function invoice(): HasOne
    {
        return $this->hasOne(Invoice::class);
    }

    /** Customers & delivery (Phase 9). */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function customerAddress(): BelongsTo
    {
        return $this->belongsTo(CustomerAddress::class, 'customer_address_id');
    }

    /**
     * Where this delivery is going, however it was captured.
     *
     * A saved customer address wins; otherwise the line the cashier typed on
     * the order. Everything that shows an address — the delivery board, the
     * rider's slip, the receipt, the reports — goes through here, so a
     * one-off delivery reads the same as a regular's.
     */
    public function deliveryAddressLine(): ?string
    {
        $saved = $this->relationLoaded('customerAddress')
            ? $this->customerAddress
            : ($this->customer_address_id ? $this->customerAddress : null);

        return $saved?->oneLine() ?: ($this->delivery_address ?: null);
    }

    /** The zone the till picked for this delivery (the address only suggests one). */
    public function deliveryZone(): BelongsTo
    {
        return $this->belongsTo(DeliveryZone::class);
    }

    public function delivery(): HasOne
    {
        return $this->hasOne(Delivery::class);
    }

    /** Table service (Phase 7) — null for takeaway/delivery. */
    public function diningTable(): BelongsTo
    {
        return $this->belongsTo(DiningTable::class);
    }

    public function tableSession(): BelongsTo
    {
        return $this->belongsTo(TableSession::class);
    }

    public function waiter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'waiter_id');
    }

    public function splits(): HasMany
    {
        return $this->hasMany(OrderSplit::class);
    }

    public function cashier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cashier_id');
    }

    /** Phase 8: the whole-bill deal that discounted this order, if any. */
    public function priceRule(): BelongsTo
    {
        return $this->belongsTo(PriceRule::class);
    }

    public function registerSession(): BelongsTo
    {
        return $this->belongsTo(RegisterSession::class, 'register_session_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** How long an EMPTY open bill may hold its table before it counts as left behind. */
    public const ABANDONED_EMPTY_AFTER_MINUTES = 10;

    /**
     * Open bills that really hold a table: anything with a live line or a
     * payment on it, and an empty one only while it is fresh (another till
     * may be ringing it up right now). A table opened and then walked away
     * from — no items, nothing paid — used to keep the table off the till's
     * Dine-in list for good.
     */
    public function scopeHoldingTable(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return $query
            ->where('status', self::STATUS_OPEN)
            ->where(fn ($q) => $q
                ->whereHas('items', fn ($i) => $i->where('is_voided', false))
                ->orWhereHas('payments')
                ->orWhere('created_at', '>', now()->subMinutes(self::ABANDONED_EMPTY_AFTER_MINUTES)));
    }

    /** Open, empty, unpaid and older than the grace period: safe to void. */
    public function scopeAbandonedEmpty(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return $query
            ->where('status', self::STATUS_OPEN)
            ->whereDoesntHave('items', fn ($i) => $i->where('is_voided', false))
            ->whereDoesntHave('payments')
            ->where('created_at', '<=', now()->subMinutes(self::ABANDONED_EMPTY_AFTER_MINUTES));
    }

    public function isOpen(): bool
    {
        return $this->status === self::STATUS_OPEN;
    }

    /** Has the order been fired to the kitchen ("Send to kitchen")? */
    public function isConfirmed(): bool
    {
        return $this->confirmed_at !== null;
    }
}