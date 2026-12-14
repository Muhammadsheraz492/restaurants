<?php

namespace App\Http\Controllers\Api\V1\Settings;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\User;
use App\Services\PermissionService;
use App\Support\Roles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Rules\RealPhone;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

/**
 * Staff logins for one tenant: who can sign in, which branch they belong to,
 * and which roles they hold.
 *
 * This is the other half of "give access to another user" — the Roles screen
 * decides what a role may reach, this screen decides who is on it.
 */
class UserController extends Controller
{
    public function __construct(protected PermissionService $permissions)
    {
    }

    public function index(Request $request): JsonResponse
    {
        // Users are not branch-scoped models, so the active branch has to be
        // applied explicitly. A non-admin's All Branches view is limited to
        // the branches assigned to that user; only admins see the full tenant.
        $branchFilter = $request->filled('branch_id')
            ? $request->string('branch_id')->toString()
            : $request->attributes->get('branch_id');
        $assignedBranchIds = $branchFilter === null && ! $request->user()->hasRole(Roles::ADMIN)
            ? $request->user()->accessibleBranches()->pluck('id')->map(fn ($id) => (int) $id)
            : null;

        $inScope = function ($q) use ($assignedBranchIds, $branchFilter) {
            $q->when($assignedBranchIds !== null, function ($q) use ($assignedBranchIds) {
                $q->where(function ($branches) use ($assignedBranchIds) {
                    $branches->whereIn('users.branch_id', $assignedBranchIds)
                        ->orWhereHas('branches', fn ($membership) => $membership->whereIn('branches.id', $assignedBranchIds->all()));
                });
            })->when($branchFilter !== null && $branchFilter !== '', function ($q) use ($branchFilter) {
                $branch = (string) $branchFilter;
                $branch === 'none'
                    ? $q->whereDoesntHave('branches')->whereNull('branch_id')
                    : $q->whereHas('branches', fn ($branches) => $branches->whereKey((int) $branch));
            });
        };

        $users = User::query()
            ->with(['roles:id,name', 'branch:id,name', 'branches:id,name,code'])
            ->where($inScope)
            ->when($request->string('search')->toString(), function ($q, $search) {
                $q->where(function ($w) use ($search) {
                    $w->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%");
                });
            })
            ->when($request->string('role')->toString(), fn ($q, $role) => $q->role($role))
            ->when($request->filled('status'), function ($q) use ($request) {
                $q->where('is_active', $request->string('status')->toString() === 'active');
            })
            ->orderBy('name')
            ->get();

        // Counted over every login in scope, never over the search/role/status
        // filters: a KPI that moves when a filter is applied is measuring the
        // filter, not the team.
        $totals = User::query()
            ->where($inScope)
            ->selectRaw('COUNT(*) as total')
            ->selectRaw('SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) as active')
            ->first();

        return response()->json([
            'data' => $users->map(fn (User $u) => $this->payload($u)),
            'meta' => [
                'total' => (int) $totals->total,
                'active' => (int) $totals->active,
                'inactive' => (int) $totals->total - (int) $totals->active,
                'admins' => User::role(Roles::ADMIN)->where('is_active', true)->where($inScope)->count(),
                // What the current filters actually matched.
                'shown' => $users->count(),
                'roles' => $this->permissions->rolesForCurrentTenant()->map(fn ($r) => [
                    'id' => $r->id,
                    'name' => $r->name,
                    'label' => $r->is_system ? Roles::label($r->name) : $r->name,
                    'description' => $r->description ?? Roles::describe($r->name),
                ])->values(),
                'branches' => ($request->user()->hasRole(Roles::ADMIN)
                    ? Branch::where('is_active', true)->orderBy('name')->get(['id', 'name'])
                    : $request->user()->accessibleBranches()->map->only(['id', 'name'])->values()),
                // Staff with no login yet: a new user is usually made FOR one
                // of them, and the two records should end up pointing at each
                // other rather than being linked by hand afterwards.
                'employees' => Employee::where('is_active', true)
                    ->whereNull('user_id')
                    ->when($branchFilter !== null && $branchFilter !== 'none', fn ($q) => $q->where('branch_id', (int) $branchFilter))
                    ->orderBy('first_name')->orderBy('last_name')
                    ->get(['id', 'first_name', 'last_name', 'email', 'mobile', 'position', 'branch_id'])
                    ->map(fn (Employee $e) => [
                        'id' => $e->id,
                        'name' => $e->name,
                        'email' => $e->email,
                        'phone' => $e->mobile,
                        'position' => $e->position,
                        'branch_id' => $e->branch_id,
                    ])->values(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validateUser($request);
        $this->assertMayManage($request, null, $data['roles'] ?? []);
        $branchIds = $this->branchIds($data);
        $defaultBranchId = $data['branch_id'] ?? $branchIds[0] ?? null;

        // The plan says how many logins this restaurant may have.
        app(\App\Services\FeatureService::class)->assertWithinLimit(
            $request->attributes->get('tenant'), 'max_users', User::count(), 'user',
        );

        $employee = ! empty($data['employee_id'])
            ? Employee::whereNull('user_id')->find($data['employee_id'])
            : null;

        $user = DB::transaction(function () use ($data, $employee, $branchIds, $defaultBranchId) {
            $user = User::create([
                'branch_id' => $defaultBranchId ?? $employee?->branch_id,
                'current_branch_id' => $defaultBranchId ?? $employee?->branch_id,
                'name' => $data['name'],
                'email' => $data['email'],
                'phone' => $data['phone'] ?? null,
                'password' => $data['password'],
                'is_active' => $data['is_active'] ?? true,
            ]);
            $user->syncBranchMemberships(
                $branchIds ?: ($employee?->branch_id ? [$employee->branch_id] : []),
                $defaultBranchId ?? $employee?->branch_id,
            );

            $this->permissions->assignRoles($user, $data['roles'] ?? []);

            // The two records point at each other from here. An employee with
            // no email on file takes the one the login was made with, so the
            // same address is not typed twice and cannot drift apart.
            $employee?->update([
                'user_id' => $user->id,
                'email' => $employee->email ?: $data['email'],
            ]);

            return $user;
        });

        return response()->json([
            'data' => $this->payload($user->fresh(['roles', 'branch', 'branches'])),
            'message' => $employee
                ? "{$user->name} can sign in, and is linked to {$employee->name}."
                : "{$user->name} can sign in.",
        ], 201);
    }

    public function show(Request $request, User $user): JsonResponse
    {
        abort_unless($this->userIsVisibleInCurrentContext($request->user(), $user), 404);

        return response()->json([
            'data' => $this->payload(
                $user->load(['roles:id,name', 'branch:id,name', 'branches:id,name,code']),
                true,
                true,
            ),
        ]);
    }

    protected function userIsVisibleInCurrentContext(User $viewer, User $subject): bool
    {
        $branchIds = $viewer->branchIdsForCurrentContext();

        if ($branchIds === null) {
            return true;
        }

        return $branchIds->contains((int) $subject->branch_id)
            || $subject->branches()->whereIn('branches.id', $branchIds->all())->exists();
    }

    public function update(Request $request, User $user): JsonResponse
    {
        $data = $this->validateUser($request, $user);
        $this->assertMayManage($request, $user, $data['roles'] ?? []);

        // Deactivating or demoting the last admin would lock the restaurant out
        // of its own settings, so both paths are refused.
        if (array_key_exists('is_active', $data) && ! $data['is_active'] && $user->hasRole(Roles::ADMIN)
            && $this->permissions->adminCount() <= 1) {
            throw ValidationException::withMessages([
                'is_active' => 'This is the only admin. Make another user an admin before disabling this one.',
            ]);
        }

        $user->fill(array_filter([
            'name' => $data['name'] ?? null,
            'email' => $data['email'] ?? null,
            'phone' => $data['phone'] ?? null,
        ], fn ($v) => $v !== null));

        if (! empty($data['password'])) {
            $user->password = $data['password'];
        }

        if (array_key_exists('is_active', $data)) {
            $user->is_active = $data['is_active'];
        }

        if (array_key_exists('branch_ids', $data) || array_key_exists('branch_id', $data)) {
            $user->syncBranchMemberships($this->branchIds($data), $data['branch_id'] ?? null);
        }

        // Who this login belongs to. Sent as null it is unlinked; sent as
        // somebody else the old link is dropped first, so a user is never
        // claimed by two employees.
        if (array_key_exists('employee_id', $data)) {
            $this->linkEmployee($user, $data['employee_id'] ? (int) $data['employee_id'] : null, $data['email'] ?? $user->email);
        }

        $user->save();

        if (array_key_exists('roles', $data)) {
            $this->permissions->assignRoles($user, $data['roles']);
        }

        return response()->json(['data' => $this->payload($user->fresh(['roles', 'branch', 'branches']))]);
    }

    /**
     * Disable a login rather than deleting it. A user is on voided orders, cash
     * movements and approvals; removing the row would orphan that history.
     */
    public function destroy(Request $request, User $user): JsonResponse
    {
        $this->assertMayManage($request, $user);

        if ($user->id === $request->user()->id) {
            throw ValidationException::withMessages([
                'user' => 'You cannot disable your own login.',
            ]);
        }

        if ($user->hasRole(Roles::ADMIN) && $this->permissions->adminCount() <= 1) {
            throw ValidationException::withMessages([
                'user' => 'This is the only admin. Make another user an admin first.',
            ]);
        }

        $user->update(['is_active' => false]);
        $user->tokens()->delete();

        return response()->json(['message' => 'Login disabled.']);
    }

    /** Turn a disabled login back on. */
    public function restore(Request $request, User $user): JsonResponse
    {
        $this->assertMayManage($request, $user);

        $user->update(['is_active' => true]);

        return response()->json(['data' => $this->payload($user->fresh(['roles', 'branch']))]);
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * Only an admin manages admins. A branch owner can manage the other logins
     * but cannot hand out the Admin role or change an admin's login - either
     * would give them everything they were deliberately not given.
     *
     * @param  array<int, string>  $roles
     */
    protected function assertMayManage(Request $request, ?User $target, array $roles = []): void
    {
        if ($target?->is_owner) {
            throw ValidationException::withMessages(['user' => "The restaurant owner's login cannot be changed."]);
        }

        if ($request->user()->hasRole(Roles::ADMIN)) {
            return;
        }

        if ($target && $target->hasRole(Roles::ADMIN)) {
            throw ValidationException::withMessages(['user' => "Only an admin can change an admin's login."]);
        }

        if (in_array(Roles::ADMIN, $roles, true)) {
            throw ValidationException::withMessages(['roles' => 'Only an admin can give the Admin role.']);
        }
    }

    protected function validateUser(Request $request, ?User $user = null): array
    {
        $required = $user ? 'sometimes' : 'required';

        return $request->validate([
            // The member of staff this login belongs to. Somebody already
            // linked to a DIFFERENT user is not on offer; the one this user is
            // already linked to obviously is.
            'employee_id' => [
                'nullable', 'integer',
                Rule::exists('employees', 'id')->where(
                    fn ($q) => $q->where('tenant_id', $request->user()->tenant_id)->where(fn ($own) => $user
                        ? $own->where(fn ($w) => $w->whereNull('user_id')->orWhere('user_id', $user->id))
                        : $own->whereNull('user_id')),
                ),
            ],
            'name' => [$required, 'string', 'max:255'],
            'email' => [
                $required, 'email', 'max:255',
                Rule::unique('users', 'email')->where('tenant_id', $request->user()->tenant_id)->ignore($user?->id),
            ],
            // Digits with the usual separators — "0300-1234567", "+92 300 1234567".
            'phone' => ['nullable', 'string', 'max:20', new RealPhone()],
            'password' => [$user ? 'nullable' : 'required', 'string', Password::defaults()],
            'branch_id' => ['nullable', 'integer', Rule::exists('branches', 'id')->where('tenant_id', $request->user()->tenant_id)],
            'branch_ids' => ['sometimes', 'array'],
            'branch_ids.*' => ['integer', Rule::exists('branches', 'id')->where(fn ($q) => $q
                ->where('tenant_id', $request->user()->tenant_id)
                ->where('is_active', true))],
            'is_active' => ['sometimes', 'boolean'],
            'roles' => ['sometimes', 'array'],
            'roles.*' => ['string'],
        ], [
            'phone.max' => 'The phone number may not be longer than 20 characters.',
        ]);
    }

    /** @return array<int, int> */
    protected function branchIds(array $data): array
    {
        return collect($data['branch_ids'] ?? [])
            ->when(
                isset($data['branch_id']) && $data['branch_id'] !== null && $data['branch_id'] !== '',
                fn ($ids) => $ids->push($data['branch_id']),
            )
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Point an employee at this login, or take the link away.
     *
     * An employee with no email on file takes the login's, so the same address
     * is not kept in two places and cannot drift apart.
     */
    protected function linkEmployee(User $user, ?int $employeeId, ?string $email): void
    {
        $current = Employee::where('user_id', $user->id)->first();

        if ($current && $current->id !== $employeeId) {
            $current->update(['user_id' => null]);
        }

        if (! $employeeId) {
            return;
        }

        $employee = Employee::find($employeeId);

        $employee?->update([
            'user_id' => $user->id,
            'email' => $employee->email ?: $email,
        ]);
    }

    protected function payload(User $user, bool $detailed = false, bool $currentContext = false): array
    {
        $employee = Employee::where('user_id', $user->id)->first(['id', 'first_name', 'last_name', 'email']);
        $branches = $user->branches;
        $visibleBranchIds = $currentContext
            ? auth()->user()?->branchIdsForCurrentContext()
            : auth()->user()?->accessibleBranchIds();
        if ($visibleBranchIds !== null) {
            $branches = $branches->whereIn('id', $visibleBranchIds->all())->values();
        }
        $primaryBranch = $branches->firstWhere('id', (int) $user->branch_id) ?? $branches->first();

        $data = [
            'id' => $user->id,
            'name' => $user->name,
            // Who they are on the staff list, when they are somebody.
            'employee_id' => $employee?->id,
            'employee' => $employee ? ['id' => $employee->id, 'name' => $employee->name, 'email' => $employee->email] : null,
            'email' => $user->email,
            'phone' => $user->phone,
            'is_active' => (bool) $user->is_active,
            'is_owner' => (bool) $user->is_owner,
            'branch' => $primaryBranch ? ['id' => $primaryBranch->id, 'name' => $primaryBranch->name] : null,
            'branch_id' => $primaryBranch?->id,
            'branches' => $branches->map(fn (Branch $branch) => [
                'id' => $branch->id,
                'name' => $branch->name,
                'code' => $branch->code,
                'is_default' => (bool) $branch->pivot?->is_default,
            ])->values()->all(),
            'branch_ids' => $branches->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
            'roles' => $user->roles->pluck('name')->values(),
            'created_at' => $user->created_at?->toIso8601String(),
        ];

        if ($detailed) {
            // Effective permissions, so an admin can answer "why can this
            // person see that screen?" without reading the role matrix.
            $data['permissions'] = $user->getAllPermissions()->pluck('name')->sort()->values();
        }

        return $data;
    }
}