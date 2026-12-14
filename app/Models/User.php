<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use BelongsToTenant, HasApiTokens, HasFactory, HasRoles, Notifiable;

    /**
     * The guard used by spatie/laravel-permission for this model's roles.
     * Every role uses the 'web' guard; the roles themselves are tenant-owned
     * (spatie "teams" mode keyed on tenant_id — see App\Support\TenantContext),
     * so one restaurant's `cashier` is a different row from another's.
     */
    protected string $guard_name = 'web';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'branch_id',
        'current_branch_id',
        'name',
        'email',
        'phone',
        'password',
        'is_active',
        'is_owner',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'manager_pin',
        'remember_token',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'is_owner' => 'boolean',
            'current_branch_id' => 'integer',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function currentBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'current_branch_id');
    }

    public function branches(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'branch_user')
            ->withPivot('is_default')
            ->withTimestamps();
    }

    /** @return \Illuminate\Support\Collection<int, Branch> */
    public function accessibleBranches(): Collection
    {
        $query = Branch::withoutGlobalScopes()
            ->where('tenant_id', $this->tenant_id)
            ->where('is_active', true)
            ->orderBy('name');

        if (! $this->hasRole(\App\Support\Roles::ADMIN)) {
            $membershipIds = $this->branchMembershipIds();
            if ($membershipIds->isNotEmpty()) {
                $query->whereIn('id', $membershipIds);
            } elseif ($this->branch_id) {
                $query->whereKey($this->branch_id);
            } else {
                $query->whereRaw('1 = 0');
            }
        }

        return $query->get();
    }

    public function canAccessBranch(Branch|int|null $branch): bool
    {
        if ($branch === null) {
            return false;
        }

        $branchId = $branch instanceof Branch ? (int) $branch->id : (int) $branch;
        $tenantId = $branch instanceof Branch
            ? (int) $branch->tenant_id
            : (int) Branch::withoutGlobalScopes()->whereKey($branchId)->value('tenant_id');

        if ($tenantId !== (int) $this->tenant_id) {
            return false;
        }

        return $this->accessibleBranches()->contains(fn (Branch $allowed) => (int) $allowed->id === $branchId);
    }

    /**
     * Users with multiple assigned branches may view them together. Tenant
     * admins are the only users whose all-branches view spans the whole tenant.
     */
    public function canViewAllBranches(): bool
    {
        return $this->hasRole(\App\Support\Roles::ADMIN)
            || $this->accessibleBranches()->count() > 1;
    }

    /** @return Collection<int, int>|null Null means every tenant branch. */
    public function accessibleBranchIds(): ?Collection
    {
        if ($this->hasRole(\App\Support\Roles::ADMIN)) {
            return null;
        }

        return $this->accessibleBranches()->pluck('id')->map(fn ($id) => (int) $id);
    }

    /**
     * Branch IDs visible in the current navigation context.
     *
     * `null` means an admin is viewing the whole tenant. A non-admin's null
     * current branch means all of their assigned branches, never all tenant
     * branches.
     *
     * @return Collection<int, int>|null
     */
    public function branchIdsForCurrentContext(): ?Collection
    {
        if ($this->current_branch_id !== null) {
            return collect([(int) $this->current_branch_id]);
        }

        if ($this->hasRole(\App\Support\Roles::ADMIN)) {
            return null;
        }

        return $this->accessibleBranchIds();
    }

    /**
     * Keep restricted users on a valid branch automatically. A null current
     * branch is meaningful only for an allowed all-branches view.
     */
    public function ensureCurrentBranch(): ?Branch
    {
        $branches = $this->accessibleBranches();

        if ($this->current_branch_id !== null) {
            $current = $branches->firstWhere('id', (int) $this->current_branch_id);

            if ($current) {
                return $current;
            }
        }

        if ($this->canViewAllBranches()) {
            return null;
        }

        $fallback = $branches->first();

        if ($fallback) {
            $this->forceFill([
                'current_branch_id' => $fallback->id,
                'branch_id' => $this->branch_id ?: $fallback->id,
            ])->saveQuietly();
        }

        return $fallback;
    }

    /** @return Collection<int, int> */
    public function branchMembershipIds(): Collection
    {
        return DB::table('branch_user')
            ->where('user_id', $this->id)
            ->pluck('branch_id')
            ->map(fn ($id) => (int) $id);
    }

    public function syncBranchMemberships(array $branchIds, int|string|null $defaultId = null): void
    {
        $ids = collect($branchIds)
            ->filter(fn ($id) => $id !== null && $id !== '')
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->values();

        $default = $ids->contains((int) $defaultId)
            ? (int) $defaultId
            : $ids->first();

        $pivot = $ids->mapWithKeys(fn (int $id) => [
            $id => ['is_default' => $id === $default],
        ])->all();

        $this->branches()->sync($pivot);

        $current = (int) ($this->current_branch_id ?: 0);
        $current = $ids->contains($current) ? $current : ($default ?: null);

        $this->forceFill([
            'branch_id' => $default ?: null,
            'current_branch_id' => $current,
        ])->save();
    }

    public function setCurrentBranch(Branch|int|null $branch): bool
    {
        if ($branch === null) {
            if (! $this->canViewAllBranches()) {
                return false;
            }

            return $this->forceFill([
                'current_branch_id' => null,
            ])->save();
        }

        $branchModel = $branch instanceof Branch
            ? $branch
            : Branch::withoutGlobalScopes()->find($branch);

        if (! $branchModel || ! $branchModel->is_active || ! $this->canAccessBranch($branchModel)) {
            return false;
        }

        // Keep legacy controllers/services on the selected branch while the
        // new current_branch_id becomes the canonical navigation context.
        return $this->forceFill([
            'current_branch_id' => $branchModel->id,
            'branch_id' => $branchModel->id,
        ])->save();
    }

}
