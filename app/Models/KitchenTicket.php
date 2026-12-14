<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One order's work for one station, created when the order is fired. Its lines
 * are snapshots (see KitchenTicketItem) so the ticket survives later cart edits.
 */
class KitchenTicket extends Model
{
    use BelongsToTenant;

    public const STATUS_NEW = 'new';
    public const STATUS_PREPARING = 'preparing';
    public const STATUS_BUMPED = 'bumped';
    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'tenant_id',
        'branch_id',
        'station_id',
        'order_id',
        'order_number',
        'order_type',
        'table_label',
        'business_date',
        'round',
        'status',
        'display_on_board',
        'notes',
        'prep_started_at',
        'bumped_at',
        'recalled_at',
        'created_by',
        'bumped_by',
    ];

    protected function casts(): array
    {
        return [
            'business_date' => 'date',
            'round' => 'integer',
            'display_on_board' => 'boolean',
            'prep_started_at' => 'datetime',
            'bumped_at' => 'datetime',
            'recalled_at' => 'datetime',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function station(): BelongsTo
    {
        return $this->belongsTo(Station::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(KitchenTicketItem::class)->orderBy('sort_order');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** A ticket the kitchen is still working (shown on the board). */
    public function isOpen(): bool
    {
        return ! in_array($this->status, [self::STATUS_BUMPED, self::STATUS_CANCELLED], true);
    }
}
