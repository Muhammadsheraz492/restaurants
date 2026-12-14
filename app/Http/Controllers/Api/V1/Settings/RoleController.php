<?php

namespace App\Http\Controllers\Api\V1\Settings;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\PermissionService;
use App\Support\Permissions;
use App\Support\Roles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Spatie\Permission\Models\Role;

/**
 * Roles & permissions for one tenant.
 *
 * `index` hands the Vue screen everything it needs in a single round trip: the
 * permission catalogue laid out as the sidebar is (groups → screens →
 * abilities), plus every role with the permissions it currently holds and how
 * many users are on it.
 */
class RoleController extends Controller
{
    public function __construct(protected PermissionService $permissions)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $this->permissions->ensureCatalogue();

        $counts = $this->userCountsByRole();
        $totalScreens = count(Permissions::modules());

        // Every role, priced up once. The KPIs are counted over THIS set and
        // the filters applied after, so narrowing the list does not rewrite the
        // headline figures underneath it.
        $all = $this->permissions
            ->rolesForCurrentTenant()
            ->map(fn (Role $role) => $this->payload($role, $counts))
            ->values();

        $search = mb_strtolower(trim((string) $request->query('q', '')));
        $type = (string) $request->query('type', '');
        $access = (string) $request->query('access', '');
        $usage = (string) $request->query('usage', '');

        $rows = $all
            ->when($search !== '', fn ($c) => $c->filter(
                fn (array $r) => str_contains(mb_strtolower($r['label']), $search)
                    || str_contains(mb_strtolower((string) $r['description']), $search)
                    || str_contains(mb_strtolower($r['name']), $search),
            ))
            ->when($type !== '', fn ($c) => $c->filter(
                fn (array $r) => $type === 'system' ? $r['is_system'] : ! $r['is_system'],
            ))
            ->when($access !== '', fn ($c) => $c->filter(function (array $r) use ($access, $totalScreens) {
                if ($access === 'full') {
                    return $r['screens_count'] >= $totalScreens;
                }
                if ($access === 'none') {
                    return $r['screens_count'] === 0;
                }

                return $r['screens_count'] > 0 && $r['screens_count'] < $totalScreens;
            }))
            ->when($usage !== '', fn ($c) => $c->filter(
                fn (array $r) => $usage === 'assigned' ? $r['users_count'] > 0 : $r['users_count'] === 0,
            ))
            ->values();

        return response()->json([
            'data' => $rows,
            'catalogue' => $this->permissions->catalogueTree(),
            'meta' => [
                'admin_role' => Roles::ADMIN,
                'total_permissions' => count(Permissions::all()),
                'total_modules' => $totalScreens,
                'total_screens' => $totalScreens,
                'kpis' => [
                    'total' => $all->count(),
                    'system' => $all->where('is_system', true)->count(),
                    'custom' => $all->where('is_system', false)->count(),
                    // A role nobody holds grants nothing to anybody — worth
                    // seeing, because it is usually either new or forgotten.
                    'unused' => $all->where('users_count', 0)->count(),
                    'assigned_users' => array_sum($counts),
                ],
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60', 'regex:/^[\pL\pN][\pL\pN \-_]*$/u'],
            'description' => ['nullable', 'string', 'max:255'],
            'permissions' => ['array'],
            'permissions.*' => ['string'],
            'copy_from' => ['nullable', 'integer'],
        ], [
            'name.regex' => 'Use letters, numbers, spaces, hyphens and underscores only.',
        ]);

        // "Start from an existing role" — the quickest way to make a Head Chef
        // that is a Kitchen role plus two extras.
        $permissions = $data['permissions'] ?? [];

        if (! empty($data['copy_from'])) {
            $source = $this->findRole((int) $data['copy_from']);
            $permissions = $source->permissions->pluck('name')->all();
        }
        $this->assertMayGrant($request, $permissions);

        $role = $this->permissions->createRole(
            $data['name'],
            $data['description'] ?? null,
            $permissions,
        );

        return response()->json(['data' => $this->payload($role, $this->userCountsByRole())], 201);
    }

    /**
     * One role in full: what it reaches, screen by screen, and who is on it.
     *
     * The list can only say "9 of 34 screens"; this says WHICH nine, grouped
     * the way the sidebar is, so "why can the waiter not open that?" is
     * answered by reading rather than by opening the edit matrix.
     */
    public function show(int $role): JsonResponse
    {
        $model = $this->findRole($role);
        $payload = $this->payload($model, $this->userCountsByRole());
        $granted = collect($payload['permissions']);

        $groups = collect(Permissions::tree())->map(function (array $group, string $groupKey) use ($granted) {
            $modules = collect($group['modules'])->map(function (array $definition, string $moduleKey) use ($granted) {
                $abilities = collect($definition['abilities'])
                    ->map(fn (string $label, string $ability) => [
                        'key' => $ability,
                        'label' => $label,
                        'permission' => Permissions::p($moduleKey, $ability),
                        'granted' => $granted->contains(Permissions::p($moduleKey, $ability)),
                    ])
                    ->values();

                return [
                    'key' => $moduleKey,
                    'label' => $definition['label'],
                    'abilities' => $abilities->all(),
                    'granted_count' => $abilities->where('granted', true)->count(),
                    'total_count' => $abilities->count(),
                ];
            })->values();

            return [
                'key' => $groupKey,
                'label' => $group['label'],
                'modules' => $modules->all(),
                'granted_count' => $modules->sum('granted_count'),
                'total_count' => $modules->sum('total_count'),
            ];
        })->values();

        $users = User::query()
            ->with('branch:id,name')
            ->whereHas('roles', fn ($q) => $q->where('name', $model->name))
            ->orderBy('name')
            ->get()
            ->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'is_active' => (bool) $u->is_active,
                'branch' => $u->branch?->name,
            ]);

        return response()->json([
            'data' => $payload + [
                'groups' => $groups->all(),
                'users' => $users->all(),
            ],
            'meta' => [
                'total_permissions' => count(Permissions::all()),
                'total_screens' => count(Permissions::modules()),
            ],
        ]);
    }

    public function update(Request $request, int $role): JsonResponse
    {
        $model = $this->findRole($role);

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:60', 'regex:/^[\pL\pN][\pL\pN \-_]*$/u'],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'permissions' => ['sometimes', 'array'],
            'permissions.*' => ['string'],
        ], [
            'name.regex' => 'Use letters, numbers, spaces, hyphens and underscores only.',
        ]);

        $this->assertMayGrant($request, $data['permissions'] ?? [], $model);

        $updated = $this->permissions->updateRole(
            $model,
            $data['name'] ?? null,
            array_key_exists('description', $data) ? $data['description'] : null,
            $data['permissions'] ?? null,
        );

        return response()->json(['data' => $this->payload($updated, $this->userCountsByRole())]);
    }

    public function destroy(int $role): JsonResponse
    {
        $this->permissions->deleteRole($this->findRole($role));

        return response()->json(['message' => 'Role deleted.']);
    }

    /**
     * Route-model binding would happily resolve another tenant's role, so roles
     * are always looked up through the tenant filter by hand.
     */
    protected function assertMayGrant(Request $request, array $permissions, ?Role $target = null): void
    {
        $actor = $request->user();
        if ($actor->hasRole(Roles::ADMIN)) {
            return;
        }

        if ($target && $target->name === Roles::ADMIN) {
            throw \Illuminate\Validation\ValidationException::withMessages(['role' => 'Only an admin can change the Admin role.']);
        }

        $already = $target ? $target->permissions->pluck('name')->all() : [];
        $held = $actor->getAllPermissions()->pluck('name')->all();
        $beyond = array_values(array_diff($permissions, $already, $held));

        if ($beyond !== []) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'permissions' => 'You can only give a role permissions you have yourself.',
            ]);
        }
    }

    protected function findRole(int $id): Role
    {
        return $this->permissions->rolesForCurrentTenant()->firstWhere('id', $id)
            ?? abort(404, 'Role not found.');
    }

    /** @return array<string, int> role name => number of users holding it */
    protected function userCountsByRole(): array
    {
        return User::query()
            ->with('roles:id,name')
            ->get()
            ->flatMap(fn (User $u) => $u->roles->pluck('name'))
            ->countBy()
            ->all();
    }

    /** @param  array<string, int>  $counts */
    protected function payload(Role $role, array $counts): array
    {
        $granted = $role->permissions->pluck('name');
        $isAdmin = $role->name === Roles::ADMIN;
        $names = $isAdmin ? collect(Permissions::all()) : $granted;

        // The Roles screen grants a whole screen at a time, so it counts in
        // screens rather than in the permissions underneath them.
        $screens = collect(Permissions::modules())
            ->filter(fn (array $definition, string $module) => collect(Permissions::forModule($module))
                ->every(fn (string $permission) => $names->contains($permission)))
            ->count();

        return [
            'id' => $role->id,
            'name' => $role->name,
            'label' => $role->is_system ? Roles::label($role->name) : $role->name,
            'description' => $role->description ?? Roles::describe($role->name),
            'is_system' => (bool) $role->is_system,
            // The admin role is the way back into the system, so the UI shows
            // its matrix read-only and the service always keeps it complete.
            'is_locked' => $isAdmin,
            'users_count' => $counts[$role->name] ?? 0,
            'permissions' => $names->values()->all(),
            'permissions_count' => $names->count(),
            'screens_count' => $screens,
        ];
    }
}
