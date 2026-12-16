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

    /**
     * How wide the receipt is drawn, in mm. An 80mm roll's head prints at
     * most ~72mm, and many printers less, or offset to the right — so the
     * Total column was being cut off. 68 clears every 80mm printer seen so
     * far; a branch whose printer reaches further can widen it, a 58mm roll
     * uses 48.
     */
    public const PRINT_WIDTH_DEFAULT = 68;

    /** @return array<int, int> */
    public static function printWidthOptions(): array
    {
        return [72, 70, 68, 66, 64, 48];
    }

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
            'print_width_mm' => in_array((int) ($stored['print_width_mm'] ?? 0), self::printWidthOptions(), true)
                ? (int) $stored['print_width_mm']
                : self::PRINT_WIDTH_DEFAULT,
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

        if (array_key_exists('print_width_mm', $values)) {
            $current['print_width_mm'] = (int) $values['print_width_mm'];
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
