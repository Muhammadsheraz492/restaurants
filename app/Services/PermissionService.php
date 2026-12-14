<?php

namespace App\Services;

use App\Models\User;
use App\Support\Permissions;
use App\Support\Roles;
use App\Support\TenantContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Everything to do with tenant roles and what they may reach.
 *
 * Two halves:
 *  - the CATALOGUE (App\Support\Permissions) is code, global, and the same for
 *    every tenant. syncCatalogue() mirrors it into the `permissions` table.
 *  - the GRANTS are data, owned per tenant. A tenant admin edits those on the
 *    Roles & permissions screen; nothing they do can touch another tenant.
 */
class PermissionService
{
    public function __construct(protected TenantContext $context)
    {
    }

    /**
     * Make the `permissions` table match the code catalogue: create what is
     * missing, delete what has been retired. Idempotent and safe to re-run.
     *
     * Permissions that take over from older ones (Permissions::CARRIED_OVER)
     * are created first, with the old grants copied across, so retiring the
     * old names below never takes a screen away from anyone.
     *
     * @return array{created: int, removed: int, carried: int}
     */
    public function syncCatalogue(): array
    {
        $carried = $this->carryOverGrants();

        $wanted = collect(Permissions::all());
        $existing = Permission::where('guard_name', Roles::GUARD)->pluck('name');

        $missing = $wanted->diff($existing);
        $retired = $existing->diff($wanted);

        foreach ($missing as $name) {
            Permission::create(['name' => $name, 'guard_name' => Roles::GUARD]);
        }

        if ($retired->isNotEmpty()) {
            Permission::where('guard_name', Roles::GUARD)->whereIn('name', $retired)->delete();
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return ['created' => $missing->count(), 'removed' => $retired->count(), 'carried' => $carried];
    }

    /**
     * Create each not-yet-existing CARRIED_OVER permission and grant it to
     * every role and user holding one of the names it takes over from. Only
     * runs for a permission the first time it appears, so re-running never
     * undoes an admin's edit.
     *
     * @return int How many permissions were carried over.
     */
    protected function carryOverGrants(): int
    {
        $carried = 0;

        foreach (Permissions::CARRIED_OVER as $to => $from) {
            if (Permission::where('guard_name', Roles::GUARD)->where('name', $to)->exists()) {
                continue;
            }

            $sourceIds = Permission::where('guard_name', Roles::GUARD)->whereIn('name', $from)->pluck('id');

            if ($sourceIds->isEmpty()) {
                continue; // a fresh install: nothing held the old names
            }

            $new = Permission::create(['name' => $to, 'guard_name' => Roles::GUARD]);

            $roleIds = DB::table('role_has_permissions')
                ->whereIn('permission_id', $sourceIds)
                ->distinct()
                ->pluck('role_id');

            foreach ($roleIds as $roleId) {
                DB::table('role_has_permissions')->insertOrIgnore([
                    'permission_id' => $new->id,
                    'role_id' => $roleId,
                ]);
            }

            $direct = DB::table('model_has_permissions')
                ->whereIn('permission_id', $sourceIds)
                ->get(['model_type', 'model_id', 'tenant_id']);

            foreach ($direct as $row) {
                DB::table('model_has_permissions')->insertOrIgnore([
                    'permission_id' => $new->id,
                    'model_type' => $row->model_type,
                    'model_id' => $row->model_id,
                    'tenant_id' => $row->tenant_id,
                ]);
            }

            $carried++;
        }

        return $carried;
    }

    /**
     * Give each built-in role of a tenant every default permission it does
     * not hold yet (Permissions::defaultsForRole) — for when the catalogue
     * gains a screen after a tenant was provisioned. Purely additive: nothing
     * a role holds is ever taken away, and custom roles are left alone.
     *
     * @param  array<int, string>  $only  Limit to these built-in role names.
     * @return array<string, array<int, string>> role name => permissions added
     *                                            (or that would be, on a dry run).
     */
    public function assignPendingForTenant(int $tenantId, array $only = [], bool $dryRun = false): array
    {
        if (! $dryRun) {
            // Creates any built-in role this tenant is missing.
            $this->seedRolesForTenant($tenantId);
        }

        return $this->context->runAs($tenantId, function () use ($only, $dryRun) {
            $pending = [];

            foreach (Roles::all() as $name) {
                if ($only && ! in_array($name, $only, true)) {
                    continue;
                }

                $role = Role::where('name', $name)
                    ->where('guard_name', Roles::GUARD)
                    ->where('tenant_id', $this->context->id())
                    ->with('permissions:id,name')
                    ->first();

                $held = $role ? $role->permissions->pluck('name')->all() : [];
                $missing = array_values(array_diff(Permissions::defaultsForRole($name), $held));

                if (! $missing) {
                    continue;
                }

                $pending[$name] = $missing;

                if (! $dryRun && $role) {
                    $role->givePermissionTo($missing);
                }
            }

            app(PermissionRegistrar::class)->forgetCachedPermissions();

            return $pending;
        });
    }

    /**
     * Ensure the catalogue exists before a screen tries to render it. Cheap
     * when everything is already in place (one count query).
     */
    public function ensureCatalogue(): void
    {
        if (Permission::where('guard_name', Roles::GUARD)->count() !== count(Permissions::all())) {
            $this->syncCatalogue();
        }
    }

    /**
     * Seed the six built-in roles for a tenant, each with its starting grants.
     * Existing roles keep whatever the admin has already set — only genuinely
     * new roles are given the defaults, so re-running never undoes an edit.
     */
    public function seedRolesForTenant(int $tenantId): void
    {
        $this->context->runAs($tenantId, function () {
            $this->syncCatalogue();

            foreach (Roles::all() as $name) {
                $role = Role::where('name', $name)
                    ->where('guard_name', Roles::GUARD)
                    ->where('tenant_id', $this->context->id())
                    ->first();

                if ($role) {
                    $role->forceFill(['is_system' => true]);
                    $stale = $role->description === null
                        || in_array($role->description, Roles::PREVIOUS_DESCRIPTIONS[$name] ?? [], true);
                    if ($stale) {
                        $role->description = Roles::describe($name);
                    }

                    $role->save();

                    continue;
                }

                $role = Role::create([
                    'name' => $name,
                    'guard_name' => Roles::GUARD,
                    'description' => Roles::describe($name),
                    'is_system' => true,
                ]);

                $role->syncPermissions(Permissions::defaultsForRole($name));
            }
        });
    }

    /**
     * Every role owned by the current tenant, newest built-ins first.
     *
     * @return Collection<int, Role>
     */
    public function rolesForCurrentTenant(): Collection
    {
        return Role::query()
            ->where('guard_name', Roles::GUARD)
            ->where('tenant_id', $this->context->id())
            ->with('permissions:id,name')
            ->orderByDesc('is_system')
            ->orderBy('name')
            ->get();
    }

    /**
     * Create a custom role for the current tenant.
     *
     * @param  array<int, string>  $permissions
     */
    public function createRole(string $name, ?string $description, array $permissions): Role
    {
        $this->guardUniqueName($name);
        $this->ensureCatalogue();

        $role = Role::create([
            'name' => $name,
            'guard_name' => Roles::GUARD,
            'description' => $description,
            'is_system' => false,
        ]);

        $role->syncPermissions($this->clean($permissions));

        return $role->load('permissions:id,name');
    }

    /**
     * Update a role. Built-in roles keep their name (code and seeded data refer
     * to them by name) but their description and grants stay editable.
     *
     * @param  array<int, string>|null  $permissions
     */
    public function updateRole(Role $role, ?string $name, ?string $description, ?array $permissions): Role
    {
        $this->assertOwnedByCurrentTenant($role);
        $this->ensureCatalogue();

        if ($name !== null && $name !== $role->name) {
            if ($role->is_system) {
                throw ValidationException::withMessages([
                    'name' => 'Built-in roles cannot be renamed. Create a custom role instead.',
                ]);
            }

            $this->guardUniqueName($name, $role->id);
            $role->name = $name;
        }

        if ($description !== null) {
            $role->description = $description;
        }

        $role->save();

        if ($permissions !== null) {
            // The admin role is the way back in. Letting it be trimmed is how a
            // tenant locks itself out of its own system, so it always holds the
            // full catalogue and the UI shows it as read-only.
            $role->syncPermissions(
                $role->name === Roles::ADMIN ? Permissions::all() : $this->clean($permissions)
            );
        }

        return $role->load('permissions:id,name');
    }

    /**
     * Delete a custom role. Built-ins stay, and a role still in use has to be
     * emptied first — silently orphaning someone's login is worse than an error.
     */
    public function deleteRole(Role $role): void
    {
        $this->assertOwnedByCurrentTenant($role);

        if ($role->is_system) {
            throw ValidationException::withMessages([
                'role' => 'Built-in roles cannot be deleted. Remove its permissions instead.',
            ]);
        }

        $inUse = User::role($role)->count();

        if ($inUse > 0) {
            throw ValidationException::withMessages([
                'role' => "This role is still assigned to {$inUse} user(s). Move them to another role first.",
            ]);
        }

        $role->delete();
    }

    /**
     * Replace a user's roles. A tenant must always keep at least one admin, so
     * demoting the last one is refused.
     *
     * @param  array<int, string>  $roleNames
     */
    public function assignRoles(User $user, array $roleNames): User
    {
        $roles = Role::query()
            ->where('guard_name', Roles::GUARD)
            ->where('tenant_id', $this->context->id())
            ->whereIn('name', $roleNames)
            ->get();

        if (count($roleNames) !== $roles->count()) {
            throw ValidationException::withMessages([
                'roles' => 'One or more of those roles do not belong to this restaurant.',
            ]);
        }

        $losingAdmin = $user->hasRole(Roles::ADMIN) && ! $roles->contains('name', Roles::ADMIN);

        if ($losingAdmin && $this->adminCount() <= 1) {
            throw ValidationException::withMessages([
                'roles' => 'This is the only admin. Give another user the admin role first.',
            ]);
        }

        $user->syncRoles($roles);

        return $user->load('roles:id,name');
    }

    /** How many active users currently hold the admin role. */
    public function adminCount(): int
    {
        return User::role(Roles::ADMIN)->where('is_active', true)->count();
    }

    /**
     * The catalogue shaped for the UI: groups, their modules, and each module's
     * abilities with the full permission name attached so the matrix can bind
     * straight to a checkbox.
     */
    public function catalogueTree(): array
    {
        return collect(Permissions::tree())->map(function (array $group, string $groupKey) {
            $modules = collect($group['modules'])->map(function (array $module, string $moduleKey) {
                // Abilities are an ordered map of key => the words on its toggle,
                // so the screen reads like the job rather than like a database.
                $abilities = collect($module['abilities'])
                    ->map(fn (string $label, string $ability) => [
                        'key' => $ability,
                        'label' => $label,
                        'permission' => Permissions::p($moduleKey, $ability),
                    ])
                    ->values()
                    ->all();

                return [
                    'key' => $moduleKey,
                    'label' => $module['label'],
                    'abilities' => $abilities,
                ];
            })->values()->all();

            return [
                'key' => $groupKey,
                'label' => $group['label'],
                'modules' => $modules,
            ];
        })->values()->all();
    }

    /**
     * Drop anything not in the catalogue, and imply `view` wherever a write
     * ability was granted — a role that can edit a screen it cannot open is
     * just a confusing way of granting nothing.
     *
     * @param  array<int, string>  $permissions
     * @return array<int, string>
     */
    protected function clean(array $permissions): array
    {
        $valid = collect($permissions)->filter(fn ($p) => is_string($p) && Permissions::exists($p));

        $implied = $valid->map(function (string $permission) {
            $module = substr($permission, 0, strrpos($permission, '.'));

            return Permissions::p($module, Permissions::VIEW);
        })->filter(fn (string $p) => Permissions::exists($p));

        return $valid->merge($implied)->unique()->values()->all();
    }

    protected function guardUniqueName(string $name, ?int $ignoreId = null): void
    {
        $exists = Role::query()
            ->where('guard_name', Roles::GUARD)
            ->where('tenant_id', $this->context->id())
            ->where('name', $name)
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'name' => 'A role with that name already exists.',
            ]);
        }
    }

    /**
     * Roles are not tenant-scoped by a global scope (they are spatie's model),
     * so route-model binding could hand us another tenant's row. Check it.
     */
    protected function assertOwnedByCurrentTenant(Role $role): void
    {
        if ((int) $role->tenant_id !== (int) $this->context->id()) {
            abort(404);
        }
    }
}
