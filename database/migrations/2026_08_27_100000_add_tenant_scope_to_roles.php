<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Makes roles tenant-owned.
 *
 * Until now spatie's roles were platform-wide: one `admin` row shared by every
 * tenant. That was fine while roles were only labels, but the moment a tenant
 * admin can edit what a role may reach, a shared row means tenant A's edit
 * silently rewrites tenant B's permissions. So we switch spatie into its
 * "teams" mode with `tenant_id` as the team key: roles belong to a tenant,
 * permissions stay global (they are a fixed catalogue), and the pivots carry
 * the tenant so an assignment can never cross the boundary.
 *
 * The old global roles are handed to the tenants that are actually using them:
 * the first tenant claims the existing rows, every other tenant gets its own
 * copy, and each user's role assignment is repointed at its own tenant's row.
 *
 * Also adds `description` and `is_system` to roles so the UI can explain a role
 * and protect the six built-ins from being renamed or deleted.
 */
return new class extends Migration
{
    /** The six roles seeded for every tenant; see App\Support\Roles. */
    private const BUILT_IN = ['admin', 'manager', 'cashier', 'kitchen', 'waiter', 'storekeeper'];

    public function up(): void
    {
        Schema::table('roles', function (Blueprint $table) {
            $table->string('description')->nullable()->after('guard_name');
            $table->boolean('is_system')->default(false)->after('description');
        });

        $this->splitGlobalRolesPerTenant();
    }

    /**
     * Give every tenant its own copy of the roles that used to be shared, then
     * repoint each user's assignment at the copy belonging to their tenant.
     */
    private function splitGlobalRolesPerTenant(): void
    {
        $tenantIds = DB::table('tenants')->orderBy('id')->pluck('id');

        if ($tenantIds->isEmpty()) {
            // Nothing live yet — leave the orphan global rows for
            // TenantProvisioningService to replace on the next provision.
            DB::table('roles')->whereNull('tenant_id')->delete();

            return;
        }

        $globalRoles = DB::table('roles')->whereNull('tenant_id')->get();

        if ($globalRoles->isEmpty()) {
            return;
        }

        // roleMap[tenantId][roleName] => role id owned by that tenant.
        $roleMap = [];
        $first = $tenantIds->first();

        foreach ($globalRoles as $role) {
            // The first tenant simply keeps the existing rows.
            DB::table('roles')->where('id', $role->id)->update([
                'tenant_id' => $first,
                'is_system' => in_array($role->name, self::BUILT_IN, true),
            ]);

            $roleMap[$first][$role->name] = $role->id;

            foreach ($tenantIds->skip(1) as $tenantId) {
                $roleMap[$tenantId][$role->name] = DB::table('roles')->insertGetId([
                    'tenant_id' => $tenantId,
                    'name' => $role->name,
                    'guard_name' => $role->guard_name,
                    'is_system' => in_array($role->name, self::BUILT_IN, true),
                    'created_at' => $role->created_at,
                    'updated_at' => now(),
                ]);
            }
        }

        // Copy the permission grants of the first tenant's roles onto the
        // clones so every tenant starts from the same place.
        foreach ($globalRoles as $role) {
            $grants = DB::table('role_has_permissions')->where('role_id', $role->id)->pluck('permission_id');

            foreach ($tenantIds->skip(1) as $tenantId) {
                foreach ($grants as $permissionId) {
                    DB::table('role_has_permissions')->insertOrIgnore([
                        'role_id' => $roleMap[$tenantId][$role->name],
                        'permission_id' => $permissionId,
                    ]);
                }
            }
        }

        // Repoint every user's assignment at their own tenant's role row.
        $assignments = DB::table('model_has_roles')->get();

        foreach ($assignments as $assignment) {
            $tenantId = DB::table('users')->where('id', $assignment->model_id)->value('tenant_id');

            if (! $tenantId) {
                continue;
            }

            $roleName = $globalRoles->firstWhere('id', $assignment->role_id)?->name;
            $target = $roleName ? ($roleMap[$tenantId][$roleName] ?? null) : null;

            DB::table('model_has_roles')
                ->where('role_id', $assignment->role_id)
                ->where('model_id', $assignment->model_id)
                ->where('model_type', $assignment->model_type)
                ->update([
                    'role_id' => $target ?? $assignment->role_id,
                    'tenant_id' => $tenantId,
                ]);
        }

        DB::table('model_has_permissions')->update([
            'tenant_id' => DB::raw('(select tenant_id from users where users.id = model_has_permissions.model_id)'),
        ]);
    }

    public function down(): void
    {
        // Collapse back to one shared row per role name before the column goes.
        $keep = DB::table('roles')->orderBy('id')->get()->unique('name');

        DB::table('roles')->whereNotIn('id', $keep->pluck('id'))->delete();

        Schema::table('model_has_permissions', function (Blueprint $table) {
            $table->dropColumn('tenant_id');
        });

        Schema::table('model_has_roles', function (Blueprint $table) {
            $table->dropColumn('tenant_id');
        });

        Schema::table('roles', function (Blueprint $table) {
            $table->dropColumn(['tenant_id', 'description', 'is_system']);
        });

        Schema::table('roles', function (Blueprint $table) {
            $table->unique(['name', 'guard_name'], 'roles_name_guard_name_unique');
        });
    }
};