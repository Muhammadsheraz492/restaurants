<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A snapshotted line on a kitchen ticket. order_item_id is a nullable reference
 * only — the order's lines are rewritten on every cart edit, so the display data
 * (name/quantity/modifiers/halves) lives here and never changes once fired.
 */
class KitchenTicketItem extends Model
{
    use BelongsToTenant;

    public const STATUS_NEW = 'new';
    public const STATUS_PREPARING = 'preparing';
    public const STATUS_BUMPED = 'bumped';
    public const STATUS_VOIDED = 'voided';

    protected $fillable = [
        'tenant_id',
        'kitchen_ticket_id',
        'order_item_id',
        'menu_item_id',
        'name',
        'quantity',
        'modifiers',
        'halves',
        'is_half_and_half',
        'notes',
        'status',
        'prep_started_at',
        'bumped_at',
        'recalled_at',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'modifiers' => 'array',
            'halves' => 'array',
            'is_half_and_half' => 'boolean',
            'quantity' => 'integer',
            'sort_order' => 'integer',
            'prep_started_at' => 'datetime',
            'bumped_at' => 'datetime',
            'recalled_at' => 'datetime',
        ];
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(KitchenTicket::class, 'kitchen_ticket_id');
    }

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class);
    }

    public function menuItem(): BelongsTo
    {
        return $this->belongsTo(MenuItem::class);
    }
}