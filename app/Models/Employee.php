<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A member of staff. user_id is nullable because plenty of people are paid but
 * never sign in — a kitchen porter has a salary, not a password.
 *
 * One column per concept: first_name/last_name (the full name is the `name`
 * accessor below), mobile, national_id, position, joining_date.
 *
 * Position (rider, waiter, cashier…) is a LABEL only. It never decides how
 * someone is paid — any employee can be on a fixed, hybrid or commission-only
 * SalaryStructure regardless of the job they do.
 */
class Employee extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'branch_id', 'user_id', 'code', 'first_name', 'last_name',
        'email', 'mobile', 'national_id', 'date_of_birth', 'gender', 'city',
        'address', 'department', 'position', 'employee_type', 'joining_date',
        'left_on', 'is_active', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'date_of_birth' => 'date',
            'joining_date' => 'date',
            'left_on' => 'date',
            'is_active' => 'boolean',
        ];
    }

    public const TYPE_FULL_TIME = 'full_time';
    public const TYPE_PART_TIME = 'part_time';
    public const TYPE_CONTRACT = 'contract';
    public const TYPE_INTERN = 'intern';
    public const TYPE_PROBATION = 'probation';

    /**
     * "Ayesha Khan" — replaces the dropped `name` column. Read-only: set
     * first_name and last_name instead. Not a column, so query and sort on
     * first_name / last_name rather than on `name`.
     */
    protected function name(): Attribute
    {
        return Attribute::get(fn () => trim("{$this->first_name} {$this->last_name}"));
    }

    /** @return array<string, string> */
    public static function positionOptions(): array
    {
        return [
            'manager' => 'Manager',
            'supervisor' => 'Supervisor',
            'chef' => 'Chef',
            'cook' => 'Cook',
            'waiter' => 'Waiter',
            'cashier' => 'Cashier',
            'rider' => 'Rider',
            'kitchen_staff' => 'Kitchen staff',
            'cleaner' => 'Cleaner',
            'other' => 'Other',
        ];
    }

    /** @return array<string, string> */
    public static function employeeTypeOptions(): array
    {
        return [
            self::TYPE_FULL_TIME => 'Full time',
            self::TYPE_PART_TIME => 'Part time',
            self::TYPE_CONTRACT => 'Contract',
            self::TYPE_INTERN => 'Intern',
            self::TYPE_PROBATION => 'Probation',
        ];
    }

    /** Every pay arrangement this person has had — a raise is a new row. */
    public function salaryStructures(): HasMany
    {
        return $this->hasMany(SalaryStructure::class);
    }

    /** The structure in force on a given date, exactly. */
    public function salaryOn(string $date): ?SalaryStructure
    {
        return $this->salaryStructures()
            ->whereDate('effective_from', '<=', $date)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $date))
            ->orderByDesc('effective_from')
            ->first();
    }

    /**
     * What payroll pays this person for a date — the structure in force, or
     * the earliest one on file when the date predates it.
     *
     * The fallback matters because a rate is nearly always entered AFTER the
     * fact: somebody sets a salary up in September, then runs August, and
     * without it they would be skipped entirely despite a month of marked
     * attendance. Re-running a period they were genuinely not employed for is
     * the rarer mistake, and an empty payslip hides it badly.
     */
    public function salaryFor(string $date): ?SalaryStructure
    {
        return $this->salaryOn($date)
            ?? $this->salaryStructures()->orderBy('effective_from')->first();
    }

    /** The commission ledger: one row per delivery, order or shift that earned money. */
    public function commissions(): HasMany
    {
        return $this->hasMany(Commission::class);
    }

    /** The ways this person earns commission. Several can apply at once. */
    public function commissionRules(): HasMany
    {
        return $this->hasMany(CommissionRule::class);
    }

    public function attendance(): HasMany
    {
        return $this->hasMany(Attendance::class);
    }

    public function advances(): HasMany
    {
        return $this->hasMany(Advance::class);
    }

    public function deductions(): HasMany
    {
        return $this->hasMany(Deduction::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** Every branch where this employee is allowed to work. */
    public function branches(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'branch_employee')->withTimestamps();
    }

    /** Include the home branch and every branch membership. */
    public function scopeForBranch($query, int $branchId)
    {
        return $query->where(function ($branchQuery) use ($branchId) {
            $branchQuery
                ->where($this->getTable().'.branch_id', $branchId)
                ->orWhereHas('branches', fn ($branches) => $branches->whereKey($branchId));
        });
    }
}
