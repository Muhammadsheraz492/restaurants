<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\LoyaltyService;
use App\Support\TenantContext;
use Illuminate\Console\Command;

/**
 * Ages out loyalty points that have passed their expiry date (req Phase 9).
 * Runs per tenant inside that tenant's context, because the loyalty models are
 * tenant-scoped and a scheduled command has no request to resolve one from.
 */
class ExpireLoyaltyPoints extends Command
{
    protected $signature = 'loyalty:expire {--tenant= : Limit to one tenant id} {--dry-run}';

    protected $description = 'Expire loyalty points that have passed their expiry date';

    public function handle(LoyaltyService $loyalty, TenantContext $context): int
    {
        if ((int) config('loyalty.expiry_months', 12) === 0) {
            $this->info('Loyalty expiry is disabled (loyalty.expiry_months = 0).');

            return self::SUCCESS;
        }

        $tenants = Tenant::query()
            ->when($this->option('tenant'), fn ($q, $id) => $q->whereKey($id))
            ->get();

        $total = 0;

        foreach ($tenants as $tenant) {
            $context->set($tenant->id);

            if ($this->option('dry-run')) {
                $this->line("[dry-run] would expire points for tenant {$tenant->id} ({$tenant->name})");
                continue;
            }

            $points = $loyalty->expireDue();
            $total += $points;

            if ($points > 0) {
                $this->line("Tenant {$tenant->id} ({$tenant->name}): expired {$points} points");
            }
        }

        $this->info("Done. {$total} point(s) expired across {$tenants->count()} tenant(s).");

        return self::SUCCESS;
    }
}
