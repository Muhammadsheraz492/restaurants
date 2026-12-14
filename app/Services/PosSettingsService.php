<?php

namespace App\Services;

use App\Models\Setting;
use App\Support\TenantContext;

class PosSettingsService
{
    public const KEY_POS = 'pos';

    /** Where a fired round goes. */
    public const DISPATCH_PRINT = 'print';
    public const DISPATCH_BOARD = 'board';
    public const DISPATCH_BOTH = 'both';

    public function __construct(protected TenantContext $tenant)
    {
    }

    /** @return array<int, string> */
    public static function dispatchOptions(): array
    {
        return [self::DISPATCH_PRINT, self::DISPATCH_BOARD, self::DISPATCH_BOTH];
    }

    /**
     * The defaults as the till should read them.
     *
     * @return array<string, mixed>
     */
    public function forTenant(?int $tenantId = null, ?int $branchId = null): array
    {
        $stored = $this->read($tenantId, $branchId);

        $dispatch = $stored['kitchen_dispatch'] ?? self::DISPATCH_BOTH;

        return [
            'kitchen_dispatch' => in_array($dispatch, self::dispatchOptions(), true)
                ? $dispatch
                : self::DISPATCH_BOTH,
        ];
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public function save(array $values, ?int $branchId = null): array
    {
        $current = $this->read(null, $branchId);

        if (array_key_exists('kitchen_dispatch', $values)) {
            $current['kitchen_dispatch'] = $values['kitchen_dispatch'];
        }

        $tenantId = $this->tenant->id();

        if ($tenantId !== null) {
            Setting::withoutGlobalScopes()->updateOrCreate(
                ['tenant_id' => $tenantId, 'branch_id' => $branchId, 'key' => self::KEY_POS],
                ['value' => $current],
            );
        }

        return $this->forTenant(null, $branchId);
    }

    /** @return array<string, mixed> */
    protected function read(?int $tenantId = null, ?int $branchId = null): array
    {
        $tenantId ??= $this->tenant->id();

        if ($tenantId === null) {
            return [];
        }
        $row = Setting::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where(function ($query) use ($branchId) {
                $query->whereNull('branch_id');
                if ($branchId !== null) {
                    $query->orWhere('branch_id', $branchId);
                }
            })
            ->where('key', self::KEY_POS)
            ->when($branchId !== null, fn ($query) => $query->orderByRaw('branch_id IS NULL'))
            ->first();

        return (array) ($row?->value ?? []);
    }
}
