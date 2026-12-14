<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One visit at a table: seated → ordering → billed → closed. Everything in the
 * waiter flow hangs off this row, and its seated_at/closed_at span is what the
 * table-turn-time report measures.
 */
class TableSession extends Model
{
    use BelongsToTenant;

    public const STATUS_OPEN = 'open';
    public const STATUS_CLOSED = 'closed';

    protected $fillable = [
        'tenant_id', 'branch_id', 'dining_table_id', 'waiter_id', 'opened_by', 'closed_by',
        'covers', 'status', 'business_date', 'seated_at', 'closed_at', 'merged_into_id', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'covers' => 'integer',
            'business_date' => 'date',
            'seated_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public function isOpen(): bool
    {
        return $this->status === self::STATUS_OPEN;
    }

    /** How long the guests have been (or were) at the table, in minutes. */
    public function turnMinutes(): ?int
    {
        if (! $this->seated_at) {
            return null;
        }

        return (int) round($this->seated_at->diffInSeconds($this->closed_at ?? now()) / 60);
    }

    public function diningTable(): BelongsTo
    {
        return $this->belongsTo(DiningTable::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function waiter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'waiter_id');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /** Set when this session was absorbed into another by a merge. */
    public function mergedInto(): BelongsTo
    {
        return $this->belongsTo(TableSession::class, 'merged_into_id');
    }
}
