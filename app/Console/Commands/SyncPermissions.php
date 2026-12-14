<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\PermissionService;
use App\Support\Permissions;
use Illuminate\Console\Command;

/**
 * Mirrors the code permission catalogue (App\Support\Permissions) into the
 * database and makes sure every tenant has the six built-in roles.
 *
 * Run it after adding a screen or an ability to the catalogue. It is idempotent:
 * new permissions are created, retired ones removed, and grants an admin has
 * already edited are left exactly as they are.
 */
class SyncPermissions extends Command
{
    protected $signature = 'permissions:sync
                            {--tenant= : Only seed roles for this tenant id}';

    protected $description = 'Sync the permission catalogue and seed built-in roles for each tenant';

    public function handle(PermissionService $permissions): int
    {
        $result = $permissions->syncCatalogue();

        $this->info(sprintf(
            'Catalogue synced: %d permission(s) across %d module(s) — %d created, %d retired.',
            count(Permissions::all()),
            count(Permissions::modules()),
            $result['created'],
            $result['removed'],
        ));

        $tenants = Tenant::query()
            ->when($this->option('tenant'), fn ($q, $id) => $q->whereKey($id))
            ->orderBy('id')
            ->get();

        foreach ($tenants as $tenant) {
            $permissions->seedRolesForTenant($tenant->id);
            $this->line("  Roles seeded for [{$tenant->name}].");
        }

        $this->info('Done.');

        return self::SUCCESS;
    }
}
