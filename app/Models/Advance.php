<?php

namespace App\Models;

use App\Services\BusinessDayService;
use App\Models\Concerns\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Money paid to staff before payday, recovered from later payslips.
 *
 * Two kinds, same mechanics:
 *   advance  a sub taken back from the next payslip in one go
 *   loan     a larger sum spread over instalments
 *
 * A payslip that cannot cover its deductions also lands here: rather than
 * paying somebody a negative wage, the shortfall becomes an advance and comes
 * out of the next run.
 *
 * `deduction_history` records every recovery — which payslip took what, and
 * the balance after. That is what lets a recalculated draft put back exactly
 * what it took instead of guessing from the balance.
 */
class Advance extends Model
{
    use BelongsToTenant;

    public const STATUS_OUTSTANDING = 'outstanding';
    public const STATUS_RECOVERED = 'recovered';
    public const STATUS_WRITTEN_OFF = 'written_off';

    public const KIND_ADVANCE = 'advance';
    public const KIND_LOAN = 'loan';

    /** Taken back in one go, or spread over instalments. */
    public const RECOVERY_FULL = 'full';
    public const RECOVERY_INSTALMENT = 'installment';

    /** Where a recovery came from, for the history trail. */
    public const SOURCE_PAYROLL = 'payroll';
    public const SOURCE_MANUAL = 'manual';

    protected $fillable = [
        'tenant_id', 'branch_id', 'employee_id', 'reference', 'kind', 'recovery_type',
        'advanced_on', 'starts_on', 'amount', 'installment_amount',
        'installments_total', 'installments_left', 'recovered_amount',
        'deduction_history', 'payroll_run_id', 'status', 'completed_at',
        'reason', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'advanced_on' => 'date',
            'starts_on' => 'date',
            'completed_at' => 'datetime',
            'amount' => 'integer',
            'installment_amount' => 'integer',
            'recovered_amount' => 'integer',
            'deduction_history' => 'array',
        ];
    }

    /** @return array<string, string> */
    public static function kindLabels(): array
    {
        return [
            self::KIND_ADVANCE => 'Advance',
            self::KIND_LOAN => 'Loan',
        ];
    }

    /** @return array<string, string> */
    public static function recoveryLabels(): array
    {
        return [
            self::RECOVERY_FULL => 'All at once',
            self::RECOVERY_INSTALMENT => 'By instalments',
        ];
    }

    public function outstanding(): int
    {
        if ($this->status === self::STATUS_WRITTEN_OFF) {
            return 0;
        }

        return max(0, (int) $this->amount - (int) $this->recovered_amount);
    }

    public function isOutstanding(): bool
    {
        return $this->status === self::STATUS_OUTSTANDING && $this->outstanding() > 0;
    }

    /**
     * Whether recovery has begun. One issued now but scheduled to come out
     * from next month is left alone by a run before then.
     */
    public function hasStarted(?string $asOf = null): bool
    {
        if (! $this->starts_on) {
            return true;
        }

        return $this->starts_on->toDateString() <= ($asOf ?? BusinessDayService::today());
    }

    /**
     * What this would take from a payslip dated $asOf — the whole balance, or
     * one instalment, and nothing at all before it starts.
     */
    public function dueFrom(?string $asOf = null): int
    {
        if (! $this->isOutstanding() || ! $this->hasStarted($asOf)) {
            return 0;
        }

        if ($this->recovery_type === self::RECOVERY_INSTALMENT) {
            return min((int) $this->installment_amount, $this->outstanding());
        }

        return $this->outstanding();
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function payrollRun(): BelongsTo
    {
        return $this->belongsTo(PayrollRun::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
