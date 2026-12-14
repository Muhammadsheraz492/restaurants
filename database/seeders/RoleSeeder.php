<?php

namespace Database\Seeders;

use App\Models\Tenant;
use App\Services\PermissionService;
use Illuminate\Database\Seeder;

/**
 * Mirrors the permission catalogue into the database and gives every existing
 * tenant its own copy of the six built-in roles.
 *
 * Roles are tenant-owned, so there is nothing global left to seed here beyond
 * the permission list itself — a tenant with no rows yet gets them from
 * TenantProvisioningService when it is created.
 */
class RoleSeeder extends Seeder
{
    public function run(): void
    {
        $permissions = app(PermissionService::class);

        $permissions->syncCatalogue();

        foreach (Tenant::orderBy('id')->get() as $tenant) {
            $permissions->seedRolesForTenant($tenant->id);
        }
    }
}
