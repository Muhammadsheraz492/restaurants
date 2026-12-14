<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One payroll period. Posting locks the lines and writes the journal. */
class PayrollRun extends Model
{
    use BelongsToTenant;

    public const STATUS_DRAFT = 'draft';
    /** Approved: locked, advances recovered, commission paid, journal written. */
    public const STATUS_APPROVED = 'approved';
    /** What older runs called approved. */
    public const STATUS_POSTED = 'posted';
    public const STATUS_PAID = 'paid';
    public const STATUS_CANCELLED = 'cancelled';

    /** A normal salary run, or a one-off payout. */
    public const TYPE_REGULAR = 'regular';
    public const TYPE_BONUS = 'bonus';

    /** Everybody active, or only the people who were ticked. */
    public const SCOPE_ALL = 'all';
    public const SCOPE_SELECTED = 'selected';

    protected $fillable = [
        'tenant_id', 'branch_id', 'number', 'period_start', 'period_end', 'status',
        'run_type', 'target_scope', 'employee_ids', 'advance_opt_outs',
        'gross_total', 'deduction_total', 'net_total', 'posted_at', 'posted_by',
        'paid_at', 'paid_by', 'created_by', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'period_start' => 'date',
            'period_end' => 'date',
            'employee_ids' => 'array',
            'advance_opt_outs' => 'array',
            'gross_total' => 'integer',
            'deduction_total' => 'integer',
            'net_total' => 'integer',
            'posted_at' => 'datetime',
            'paid_at' => 'datetime',
        ];
    }

    /** @return array<string, string> */
    public static function typeLabels(): array
    {
        return [
            self::TYPE_REGULAR => 'Regular salary',
            self::TYPE_BONUS => 'Bonus',
        ];
    }

    public function isBonus(): bool
    {
        return $this->run_type === self::TYPE_BONUS;
    }

    /** Whether this run recovers an advance from one person's payslip. */
    public function recoversAdvanceFor(int $employeeId): bool
    {
        return ! in_array($employeeId, (array) $this->advance_opt_outs, true);
    }

    public function isDraft(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    /** Approved and locked, whether it was approved before or after the rename. */
    public function isApproved(): bool
    {
        return in_array($this->status, [self::STATUS_APPROVED, self::STATUS_POSTED], true);
    }

    public function isPaid(): bool
    {
        return $this->status === self::STATUS_PAID;
    }

    /** @return array<string, string> */
    public static function statusLabels(): array
    {
        return [
            self::STATUS_DRAFT => 'Draft',
            self::STATUS_APPROVED => 'Approved',
            self::STATUS_POSTED => 'Approved',
            self::STATUS_PAID => 'Paid',
            self::STATUS_CANCELLED => 'Cancelled',
        ];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(PayrollLine::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
