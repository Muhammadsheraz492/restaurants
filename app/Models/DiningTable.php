<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A table on the floor plan. x/y are percentages of the plan area, so a layout
 * dragged out on one screen lands in the same place on any other.
 *
 * `status` is a denormalised view of the live session (free → seated → ordered
 * → billed) kept on the row so the plan renders from one cheap query; the
 * TableService is the only thing that writes it.
 */
class DiningTable extends Model
{
    use BelongsToTenant;

    public const STATUS_FREE = 'free';
    public const STATUS_SEATED = 'seated';
    public const STATUS_ORDERED = 'ordered';
    public const STATUS_BILLED = 'billed';

    protected $fillable = [
        'tenant_id', 'branch_id', 'floor_id', 'number', 'seats',
        'x', 'y', 'shape', 'status', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'seats' => 'integer',
            'x' => 'decimal:2',
            'y' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    /** @return list<string> */
    public static function statuses(): array
    {
        return [self::STATUS_FREE, self::STATUS_SEATED, self::STATUS_ORDERED, self::STATUS_BILLED];
    }

    public function isFree(): bool
    {
        return $this->status === self::STATUS_FREE;
    }

    public function floor(): BelongsTo
    {
        return $this->belongsTo(Floor::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(TableSession::class);
    }

    /** The visit currently sitting here, if any. */
    public function openSession(): HasOne
    {
        return $this->hasOne(TableSession::class)->where('status', TableSession::STATUS_OPEN);
    }

    /** Unpaid bills sitting on this table right now — at most one, by rule. */
    public function openOrders(): HasMany
    {
        return $this->hasMany(Order::class)->where('status', Order::STATUS_OPEN);
    }

    /**
     * Does a table at (x, y) sit on top of this one? Tiles are about 12% of
     * the plan wide and 18% tall, so anything closer than that overlaps.
     */
    public function overlaps(float $x, float $y): bool
    {
        return abs((float) $this->x - $x) < 12 && abs((float) $this->y - $y) < 18;
    }

    /**
     * The first place on a 6 x 4 grid that none of $taken is sitting on, as
     * [x, y] percentages of the plan (the editor keeps x <= 96, y <= 92). A
     * full floor falls back to a small diagonal step so tables still do not
     * land exactly on top of each other.
     *
     * @param  \Illuminate\Support\Collection<int, self>  $taken
     * @return array{float, float}
     */
    public static function freeSpot($taken): array
    {
        foreach ([6, 30, 54, 78] as $y) {
            foreach ([4, 20, 36, 52, 68, 84] as $x) {
                if (! $taken->contains(fn (self $t) => $t->overlaps($x, $y))) {
                    return [(float) $x, (float) $y];
                }
            }
        }

        $step = ($taken->count() % 20) * 4;

        return [(float) min(90, 6 + $step), (float) min(86, 8 + $step)];
    }
}
