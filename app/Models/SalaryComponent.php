<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A named thing that adds to or comes off a pay packet: "House Rent",
 * "Eid Bonus", "Late fine".
 *
 * The component is only the name and the kind. What each person gets is an
 * EmployeeSalaryComponent — their own amount, their own dates.
 */
class SalaryComponent extends Model
{
    use BelongsToTenant, SoftDeletes;

    public const TYPE_EARNING = 'earning';
    public const TYPE_DEDUCTION = 'deduction';

    /** The one component the system owns: what a bonus run pays through. */
    public const CODE_BONUS = 'BONUS';

    protected $fillable = [
        'tenant_id', 'branch_id', 'name', 'code', 'type', 'category',
        'is_active', 'description', 'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /** @return array<string, string> */
    public static function typeLabels(): array
    {
        return [
            self::TYPE_EARNING => 'Earning',
            self::TYPE_DEDUCTION => 'Deduction',
        ];
    }

    /** Only a label for grouping — a restaurant can use whichever fit. */
    public static function categoryLabels(): array
    {
        return [
            'allowance' => 'Allowance',
            'bonus' => 'Bonus',
            'statutory' => 'Statutory',
            'fine' => 'Fine',
            'loan' => 'Loan',
            'other' => 'Other',
        ];
    }

    /**
     * The Bonus component, made on first use.
     *
     * A bonus run pays through a real component rather than a loose number, so
     * the payslip names it, the ledger sees an earning, and anyone can give an
     * employee a standing bonus by assigning it like any other component.
     */
    public static function bonus(int $tenantId, ?int $branchId = null): self
    {
        $query = static::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('code', self::CODE_BONUS)
            ->when($branchId === null, fn ($q) => $q->whereNull('branch_id'))
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId));

        return $query->first() ?? static::create([
            'tenant_id' => $tenantId,
            'branch_id' => $branchId,
            'code' => self::CODE_BONUS,
            'name' => 'Bonus',
            'type' => self::TYPE_EARNING,
            'category' => 'bonus',
            'is_active' => true,
            'description' => 'Paid by a bonus payroll run. Assign it to somebody with the amount they should get.',
        ]);
    }

    /** The system's own component must not be deleted out from under a run. */
    public function isSystem(): bool
    {
        return $this->code === self::CODE_BONUS;
    }

    public function isEarning(): bool
    {
        return $this->type === self::TYPE_EARNING;
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(EmployeeSalaryComponent::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
