<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One person's attendance for one business day. The minutes are worked out by
 * AttendanceService from the clock times and the shift they were rostered on;
 * hours_worked / overtime_hours mirror them for payroll and the reports.
 */
class Attendance extends Model
{
    use BelongsToTenant;

    protected $table = 'attendance';

    public const STATUS_PRESENT = 'present';
    public const STATUS_LATE = 'late';
    public const STATUS_HALF_DAY = 'half_day';
    public const STATUS_ABSENT = 'absent';
    public const STATUS_LEAVE = 'leave';
    public const STATUS_DAY_OFF = 'day_off';
    public const STATUS_INCOMPLETE = 'incomplete';

    public const METHOD_MANUAL = 'manual';
    public const METHOD_BULK = 'bulk';

    protected $fillable = [
        'tenant_id', 'branch_id', 'employee_id', 'shift_id', 'business_date',
        'clock_in', 'clock_out', 'clock_in_method', 'clock_out_method', 'status',
        'work_minutes', 'break_minutes', 'hours_worked', 'overtime_hours',
        'late_minutes', 'early_leave_minutes', 'overtime_minutes', 'notes',
        'is_manual_entry', 'edited_by', 'edited_at',
    ];

    protected function casts(): array
    {
        return [
            'business_date' => 'date',
            'clock_in' => 'datetime',
            'clock_out' => 'datetime',
            'hours_worked' => 'decimal:2',
            'overtime_hours' => 'decimal:2',
            'work_minutes' => 'integer',
            'break_minutes' => 'integer',
            'late_minutes' => 'integer',
            'early_leave_minutes' => 'integer',
            'overtime_minutes' => 'integer',
            'is_manual_entry' => 'boolean',
            'edited_at' => 'datetime',
        ];
    }

    /** @return array<string, string> status => label */
    public static function statusLabels(): array
    {
        return [
            self::STATUS_PRESENT => 'Present',
            self::STATUS_LATE => 'Late',
            self::STATUS_HALF_DAY => 'Half day',
            self::STATUS_ABSENT => 'Absent',
            self::STATUS_LEAVE => 'On leave',
            self::STATUS_DAY_OFF => 'Day off',
            self::STATUS_INCOMPLETE => 'Incomplete',
        ];
    }

    /** @return list<string> */
    public static function statuses(): array
    {
        return array_keys(self::statusLabels());
    }

    /**
     * What this day counts as for pay. A rostered day off and paid leave are
     * part of the month, so they do not dock a monthly salary; a day still
     * waiting for its clock-out counts until someone corrects it.
     */
    public function payableDays(): float
    {
        return match ($this->status) {
            self::STATUS_PRESENT, self::STATUS_LATE, self::STATUS_INCOMPLETE => 1.0,
            self::STATUS_HALF_DAY => 0.5,
            self::STATUS_LEAVE, self::STATUS_DAY_OFF => 1.0,
            default => 0.0,
        };
    }

    /** Worked minutes, falling back to the stored hours for records made before minutes were kept. */
    public function workedMinutes(): int
    {
        return (int) ($this->work_minutes ?: round((float) $this->hours_worked * 60));
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class)->withTrashed();
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'edited_by');
    }
}
