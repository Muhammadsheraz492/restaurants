<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\PermissionService;
use App\Support\Roles;
use Illuminate\Console\Command;

/**
 * Brings every tenant's built-in roles up to date with the permission
 * catalogue after new screens or permissions ship.
 *
 *  1. Syncs the catalogue: new permissions are created, retired ones removed,
 *     and permissions that take over from older ones (the separate Reports
 *     group, for instance) inherit the old grants first.
 *  2. For each tenant, gives each built-in role every default permission it
 *     does not have yet — the new Subscription screen for managers, say.
 *
 * Additive only: nothing a role already holds is taken away and custom roles
 * are untouched. Note that a default an admin deliberately removed from a
 * built-in role is granted again, so preview with --dry-run first.
 *
 *   php artisan permissions:assign --dry-run
 *   php artisan permissions:assign
 *   php artisan permissions:assign --tenant=3 --role=manager
 */
class AssignPendingPermissions extends Command
{
    protected $signature = 'permissions:assign
                            {--tenant= : Only this tenant id}
                            {--role=* : Only these built-in roles (admin, manager, cashier, kitchen, waiter, storekeeper)}
                            {--dry-run : List what would be granted without changing anything}';

    protected $description = 'Grant every tenant\'s built-in roles the default permissions they are missing';

    public function handle(PermissionService $permissions): int
    {
        $roles = $this->option('role');
        $unknown = array_diff($roles, Roles::all());

        if ($unknown) {
            $this->error('Unknown role(s): '.implode(', ', $unknown).'. Built-in roles: '.implode(', ', Roles::all()).'.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');

        if ($dryRun) {
            $this->warn('Dry run — nothing will be changed.');
        } else {
            $result = $permissions->syncCatalogue();
            $this->info(sprintf(
                'Catalogue synced: %d created, %d retired, %d carried over from older permissions.',
                $result['created'],
                $result['removed'],
                $result['carried'],
            ));
        }

        $tenants = Tenant::query()
            ->when($this->option('tenant'), fn ($q, $id) => $q->whereKey($id))
            ->orderBy('id')
            ->get();

        if ($tenants->isEmpty()) {
            $this->warn('No tenants found.');

            return self::SUCCESS;
        }

        $total = 0;

        foreach ($tenants as $tenant) {
            $pending = $permissions->assignPendingForTenant($tenant->id, $roles, $dryRun);

            if (! $pending) {
                $this->line("  [{$tenant->id}] {$tenant->name}: up to date.");

                continue;
            }

            $this->line("  [{$tenant->id}] {$tenant->name}:");

            foreach ($pending as $role => $names) {
                $total += count($names);
                $this->line(sprintf('      %-12s +%d  %s', $role, count($names), implode(', ', $names)));
            }
        }

        $this->info(sprintf(
            '%s %d permission grant(s) across %d tenant(s).',
            $dryRun ? 'Would add' : 'Added',
            $total,
            $tenants->count(),
        ));

        return self::SUCCESS;
    }
}
