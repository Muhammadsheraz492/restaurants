<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A named working pattern: Morning 10:00-18:00, Night 18:00-02:00. Deleting
 * one only hides it — attendance already marked against it keeps its name.
 */
class Shift extends Model
{
    use BelongsToTenant, SoftDeletes;

    protected $fillable = [
        'tenant_id', 'branch_id', 'name', 'code', 'starts_at', 'ends_at',
        'break_minutes', 'color', 'is_active',
    ];

    protected function casts(): array
    {
        return ['break_minutes' => 'integer', 'is_active' => 'boolean'];
    }

    /** Ends at or before it starts, so it runs past midnight. */
    public function crossesMidnight(): bool
    {
        return $this->minutes((string) $this->ends_at) <= $this->minutes((string) $this->starts_at);
    }

    /** Paid length of the shift in hours, less the unpaid break. Handles a shift crossing midnight. */
    public function paidHours(): float
    {
        $start = $this->minutes((string) $this->starts_at);
        $end = $this->minutes((string) $this->ends_at);

        if ($end <= $start) {
            $end += 24 * 60;
        }

        return round(max(0, $end - $start - (int) $this->break_minutes) / 60, 2);
    }

    /** "09:30" → 570 */
    private function minutes(string $time): int
    {
        [$h, $m] = array_map('intval', explode(':', substr($time, 0, 5)) + [0, 0]);

        return $h * 60 + $m;
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(ShiftAssignment::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
