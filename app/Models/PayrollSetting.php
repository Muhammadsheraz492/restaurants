<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** How payroll turns attendance, commission and advances into a payslip. */
class PayrollSetting extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'branch_id', 'working_days_per_month', 'working_hours_per_day', 'overtime_multiplier',
        'pay_overtime', 'pay_leave_days', 'pay_day_off_days', 'recover_advances', 'auto_advance',
        'post_on_approval',
    ];

    protected function casts(): array
    {
        return [
            'working_days_per_month' => 'integer',
            'working_hours_per_day' => 'decimal:2',
            'overtime_multiplier' => 'decimal:2',
            'pay_overtime' => 'boolean',
            'pay_leave_days' => 'boolean',
            'pay_day_off_days' => 'boolean',
            'recover_advances' => 'boolean',
            'auto_advance' => 'boolean',
            'post_on_approval' => 'boolean',
        ];
    }

    /** Resolve a branch override, falling back to the tenant-wide row. */
    public static function forTenant(int $tenantId, ?int $branchId = null): self
    {
        $query = static::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where(function ($branch) use ($branchId): void {
                $branch->whereNull('branch_id');
                if ($branchId !== null) {
                    $branch->orWhere('branch_id', $branchId);
                }
            })
            ->when($branchId !== null, fn ($query) => $query->orderByRaw('branch_id IS NULL'));

        $settings = $query->first();
        if ($settings) {
            return $settings;
        }

        return static::withoutGlobalScopes()->firstOrCreate(['tenant_id' => $tenantId, 'branch_id' => null], self::defaults());
    }

    /** Save a complete settings snapshot for the tenant or one branch. */
    public static function saveForTenant(int $tenantId, ?int $branchId, array $values): self
    {
        $settings = static::withoutGlobalScopes()->firstOrCreate(
            ['tenant_id' => $tenantId, 'branch_id' => $branchId],
            self::defaults(),
        );
        $settings->update($values);

        return $settings->fresh();
    }

    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        return [
            'working_days_per_month' => 26,
            'working_hours_per_day' => 8,
            'overtime_multiplier' => 1.5,
            'pay_overtime' => true,
            'pay_leave_days' => true,
            'pay_day_off_days' => true,
            'recover_advances' => true,
            'auto_advance' => true,
            // Most restaurants pay cash and want the cost on the day it left.
            'post_on_approval' => false,
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
