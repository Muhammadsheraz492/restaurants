<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * How attendance is measured for a restaurant. The business hours are the day
 * for anyone with no shift rostered; someone on a shift is measured against
 * the shift's own start, end and length instead.
 */
class AttendanceSetting extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'branch_id', 'business_start_time', 'business_end_time', 'working_hours',
        'grace_minutes', 'overtime_after_minutes',
        'allow_early_checkin', 'allow_early_checkout', 'calculate_overtime',
    ];

    protected function casts(): array
    {
        return [
            'working_hours' => 'decimal:2',
            'grace_minutes' => 'integer',
            'overtime_after_minutes' => 'integer',
            'allow_early_checkin' => 'boolean',
            'allow_early_checkout' => 'boolean',
            'calculate_overtime' => 'boolean',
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
            'business_start_time' => '09:00',
            'business_end_time' => '17:00',
            'working_hours' => 8,
            'grace_minutes' => 15,
            'overtime_after_minutes' => 30,
            'allow_early_checkin' => true,
            'allow_early_checkout' => true,
            'calculate_overtime' => true,
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function startTime(): string
    {
        return substr((string) $this->business_start_time, 0, 5);
    }

    public function endTime(): string
    {
        return substr((string) $this->business_end_time, 0, 5);
    }
}
