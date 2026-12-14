<?php

namespace App\Http\Controllers\Api\V1\Settings;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Rules\RealPhone;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * Branches — the restaurant's locations. Everything tenant-owned already
 * carries a `branch_id`, but until now a branch could only be created by the
 * platform provisioner, so an owner opening a second outlet had no way to add
 * it themselves. This is that screen.
 *
 * A branch is never hard-deleted once it has traded: orders, stock movements
 * and register sessions point at it, and losing that would silently rewrite
 * history. It is deactivated instead, which is what "closed this outlet"
 * actually means.
 */
class BranchController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $branches = Branch::orderBy('name')->get();

        // Counts that decide whether a branch can be removed, and that tell an
        // owner at a glance which outlet is actually being used.
        $orderCounts = DB::table('orders')
            ->select('branch_id', DB::raw('COUNT(*) as c'))
            ->whereIn('branch_id', $branches->pluck('id'))
            ->groupBy('branch_id')
            ->pluck('c', 'branch_id');

        $userCounts = DB::table('users')
            ->select('branch_id', DB::raw('COUNT(*) as c'))
            ->whereIn('branch_id', $branches->pluck('id'))
            ->where('is_active', true)
            ->groupBy('branch_id')
            ->pluck('c', 'branch_id');

        // Priced up once, so the KPIs count every outlet and the filters only
        // decide what the table shows underneath them.
        $all = $branches->map(fn (Branch $b) => $this->payload($b, $orderCounts, $userCounts));

        $search = mb_strtolower(trim((string) $request->query('q', '')));
        $status = (string) $request->query('status', '');
        $usage = (string) $request->query('usage', '');

        $rows = $all
            ->when($search !== '', fn ($c) => $c->filter(fn (array $b) => collect([
                $b['name'], $b['code'], $b['address'], $b['phone'],
            ])->filter()->contains(fn ($v) => str_contains(mb_strtolower((string) $v), $search))))
            ->when($status !== '', fn ($c) => $c->filter(
                fn (array $b) => $b['is_active'] === ($status === 'open'),
            ))
            ->when($usage !== '', fn ($c) => $c->filter(
                fn (array $b) => $usage === 'trading' ? $b['orders_count'] > 0 : $b['orders_count'] === 0,
            ))
            ->values();

        return response()->json([
            'data' => $rows,
            'meta' => [
                'kpis' => [
                    'total' => $all->count(),
                    'open' => $all->where('is_active', true)->count(),
                    'closed' => $all->where('is_active', false)->count(),
                    'staff' => (int) $all->sum('users_count'),
                    'orders' => (int) $all->sum('orders_count'),
                    // An outlet that has never taken an order is the one that
                    // can still be deleted outright rather than closed.
                    'never_traded' => $all->where('orders_count', 0)->count(),
                ],
                'shown' => $rows->count(),
            ],
        ]);
    }

    public function show(Branch $branch): JsonResponse
    {
        return response()->json(['data' => $this->payload($branch)]);
    }

    public function store(Request $request): JsonResponse
    {
        // The plan says how many outlets this restaurant may run.
        app(\App\Services\FeatureService::class)->assertWithinLimit(
            $request->attributes->get('tenant'), 'max_branches', Branch::where('is_active', true)->count(), 'branch',
        );

        $data = $request->validate($this->rules($request, true));
        $manager = [
            'name' => $data['manager_name'] ?? null,
            'email' => $data['manager_email'] ?? null,
            'password' => $data['manager_password'] ?? null,
        ];
        unset($data['manager_name'], $data['manager_email'], $data['manager_password']);

        $data['code'] = Branch::generatedCode((int) $request->user()->tenant_id);
        $branch = Branch::create($data)->refresh();

        if ($manager['name'] && $manager['email'] && $manager['password']) {
            $user = User::create([
                'tenant_id' => $branch->tenant_id,
                'branch_id' => $branch->id,
                'current_branch_id' => $branch->id,
                'name' => $manager['name'],
                'email' => $manager['email'],
                'password' => $manager['password'],
                'is_active' => true,
            ]);
            $user->syncBranchMemberships([$branch->id], $branch->id);
            app(\App\Services\PermissionService::class)->assignRoles($user, [Roles::MANAGER]);
        }

        return response()->json(['data' => $this->payload($branch)], 201);
    }

    public function update(Request $request, Branch $branch): JsonResponse
    {
        $data = $this->validated($request);

        if ($branch->is_main && array_key_exists('is_active', $data) && ! $data['is_active']) {
            return response()->json(['message' => 'The main branch cannot be closed.'], 422);
        }
        if (! $branch->is_active && ! empty($data['is_active'])) {
            app(\App\Services\FeatureService::class)->assertWithinLimit(
                $request->attributes->get('tenant'), 'max_branches', Branch::where('is_active', true)->count(), 'branch',
            );
        }

        $branch->update($data);

        return response()->json(['data' => $this->payload($branch->refresh())]);
    }

    /**
     * Close a branch. Deleted outright only if it has never been used;
     * otherwise deactivated so its history stays readable.
     */
    public function destroy(Branch $branch): JsonResponse
    {
        if ($branch->is_main) {
            return response()->json(['message' => 'The main branch cannot be closed.'], 422);
        }

        // The last active branch cannot be closed — every order, session and
        // stock movement is stamped with one, so a tenant with none can no
        // longer trade at all.
        $activeLeft = Branch::where('is_active', true)->where('id', '!=', $branch->id)->count();
        abort_if($activeLeft === 0 && $branch->is_active, 422, 'This is the only active branch — a restaurant must keep at least one.');

        $used = DB::table('orders')->where('branch_id', $branch->id)->exists()
            || DB::table('users')->where('branch_id', $branch->id)->exists();

        if ($used) {
            // Already closed: there is nothing more to do, and it must not be
            // deleted, so say so rather than claim it was just closed.
            abort_if(! $branch->is_active, 422, "{$branch->name} has orders or staff on record, so it stays closed rather than being deleted.");

            $branch->update(['is_active' => false]);

            return response()->json(['message' => 'Branch has trading history and was deactivated instead of deleted.']);
        }

        $branch->delete();

        return response()->json(['message' => 'Branch deleted.']);
    }

    /** Re-open a closed branch. */
    public function restore(Request $request, Branch $branch): JsonResponse
    {
        if (! $branch->is_active) {
            app(\App\Services\FeatureService::class)->assertWithinLimit(
                $request->attributes->get('tenant'), 'max_branches', Branch::where('is_active', true)->count(), 'branch',
            );
        }

        $branch->update(['is_active' => true]);

        return response()->json(['data' => $this->payload($branch->refresh())]);
    }

    /** @return array<string, mixed> */
    protected function validated(Request $request): array
    {
        return $request->validate($this->rules($request));
    }

    /** @return array<string, array<int, mixed>> */
    protected function rules(Request $request, bool $withManager = false): array
    {
        $rules = [
            'name' => ['required', 'string', 'max:255'],
            // The code is what a receipt or an export refers to, so it has to be
            // unique within the tenant — the table enforces that too.
            'address' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50', new RealPhone()],
            'is_active' => ['boolean'],
        ];

        if ($withManager) {
            $rules += [
                'manager_name' => ['nullable', 'string', 'max:255', 'required_with:manager_email'],
                'manager_email' => [
                    'nullable', 'email', 'max:255',
                    Rule::unique('users', 'email')->where(fn ($query) => $query->where('tenant_id', $request->user()->tenant_id)),
                    'required_with:manager_name',
                ],
                'manager_password' => ['nullable', 'string', Password::defaults(), 'required_with:manager_email'],
            ];
        }

        return $rules;
    }

    /** @return array<string, mixed> */
    protected function payload(Branch $b, $orderCounts = null, $userCounts = null): array
    {
        return [
            'id' => $b->id,
            'name' => $b->name,
            'code' => $b->code,
            'is_main' => (bool) $b->is_main,
            'address' => $b->address,
            'phone' => $b->phone,
            'is_active' => (bool) $b->is_active,
            'orders_count' => (int) ($orderCounts[$b->id] ?? 0),
            'users_count' => (int) ($userCounts[$b->id] ?? 0),
            'created_at' => optional($b->created_at)->toDateString(),
        ];
    }
}
