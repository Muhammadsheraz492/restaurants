<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One delivery run: an order leaves with a rider and comes back as cash (or
 * as a failure). The dispatched_at → delivered_at span is what the
 * delivery-time-by-zone report measures.
 */
class Delivery extends Model
{
    use BelongsToTenant;

    public const STATUS_PENDING = 'pending';
    public const STATUS_ASSIGNED = 'assigned';
    public const STATUS_OUT = 'out';
    public const STATUS_DELIVERED = 'delivered';
    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'tenant_id', 'branch_id', 'order_id', 'rider_id', 'delivery_zone_id',
        'customer_address_id', 'status', 'business_date', 'assigned_at',
        'dispatched_at', 'delivered_at', 'failure_reason', 'cod_amount',
        'collected_amount', 'settled_at', 'settled_by', 'settled_session_id', 'cash_movement_id', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'business_date' => 'date',
            'assigned_at' => 'datetime',
            'dispatched_at' => 'datetime',
            'delivered_at' => 'datetime',
            'settled_at' => 'datetime',
            'cod_amount' => 'integer',
            'collected_amount' => 'integer',
        ];
    }

    /** @return list<string> */
    public static function statuses(): array
    {
        return [
            self::STATUS_PENDING,
            self::STATUS_ASSIGNED,
            self::STATUS_OUT,
            self::STATUS_DELIVERED,
            self::STATUS_FAILED,
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** Who took the rider's cash in. */
    public function settler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'settled_by');
    }

    /** The drawer the rider's cash physically went into. */
    public function settledSession(): BelongsTo
    {
        return $this->belongsTo(RegisterSession::class, 'settled_session_id');
    }

    /** Door-to-door minutes: dispatched → delivered. */
    public function minutesOnRoad(): ?int
    {
        if (! $this->dispatched_at || ! $this->delivered_at) {
            return null;
        }

        return (int) round($this->dispatched_at->diffInSeconds($this->delivered_at) / 60);
    }

    /**
     * Minutes the clock has been running: door-to-door once the run is closed,
     * otherwise how long it has been out RIGHT NOW. A run still on the road has
     * no delivered_at, so minutesOnRoad() reads null for exactly the runs the
     * dispatcher is watching — this is what the board shows instead.
     */
    public function minutesElapsed(): ?int
    {
        if ($closed = $this->minutesOnRoad()) {
            return $closed;
        }

        $start = $this->dispatched_at ?? $this->assigned_at;

        if (! $start || in_array($this->status, [self::STATUS_DELIVERED, self::STATUS_FAILED], true)) {
            return $this->minutesOnRoad();
        }

        return (int) round($start->diffInSeconds(now()) / 60);
    }

    /** Cash still owed by the rider for this run. */
    public function outstandingCod(): int
    {
        if ($this->settled_at !== null || $this->status !== self::STATUS_DELIVERED) {
            return 0;
        }

        return max(0, (int) $this->cod_amount - (int) $this->collected_amount);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function rider(): BelongsTo
    {
        return $this->belongsTo(Rider::class);
    }

    public function zone(): BelongsTo
    {
        return $this->belongsTo(DeliveryZone::class, 'delivery_zone_id');
    }

    public function address(): BelongsTo
    {
        return $this->belongsTo(CustomerAddress::class, 'customer_address_id');
    }
}