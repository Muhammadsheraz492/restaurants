<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One roster entry: this employee, on this business day, either on a shift or
 * off. One row per employee per day.
 */
class ShiftAssignment extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'branch_id', 'shift_id', 'employee_id', 'business_date', 'is_day_off', 'notes', 'assigned_by',
    ];

    protected function casts(): array
    {
        return ['business_date' => 'date', 'is_day_off' => 'boolean'];
    }

    public function shift(): BelongsTo
    {
        // A deleted shift still names the days it was rostered on.
        return $this->belongsTo(Shift::class)->withTrashed();
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
