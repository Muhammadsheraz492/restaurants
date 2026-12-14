<?php

namespace App\Models\Concerns;

use App\Models\Scopes\TenantScope;
use App\Models\Scopes\BranchScope;
use App\Models\Branch;
use App\Models\Tenant;
use App\Support\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Applies the tenant global scope and auto-stamps tenant_id on create.
 * Use on every tenant-owned model. The tenant_id column must exist.
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope(new TenantScope);

        // Models that declare branch_id are branch-owned. Shared models such as
        // Account do not declare it and remain tenant-wide.
        if (static::class !== \App\Models\User::class
            && in_array('branch_id', (new static)->getFillable(), true)) {
            static::addGlobalScope(new BranchScope);
        }

        static::creating(function ($model) {
            $tenantId = app(TenantContext::class)->id();
            if ($tenantId !== null) {
                $model->tenant_id = $tenantId;
            }
        });
        static::saving(function ($model) {
            if ($model->exists && $model->isDirty('tenant_id') && $model->getOriginal('tenant_id') !== null) {
                throw new AuthorizationException('A record cannot be moved to another restaurant.');
            }

            // saving runs before creating, so a new row is checked against the
            // tenant creating() is about to stamp on it.
            $tenantId = ($model->exists ? null : app(TenantContext::class)->id()) ?? $model->tenant_id;

            if ($model->isDirty('branch_id') && $model->branch_id !== null && $tenantId !== null
                && ! static::branchBelongsToTenant((int) $model->branch_id, (int) $tenantId)) {
                throw new AuthorizationException('That branch does not belong to this restaurant.');
            }
        });
    }

    protected static array $verifiedBranches = [];

    protected static function branchBelongsToTenant(int $branchId, int $tenantId): bool
    {
        $key = $tenantId.':'.$branchId;

        return static::$verifiedBranches[$key] ??= Branch::withoutGlobalScopes()
            ->whereKey($branchId)
            ->where('tenant_id', $tenantId)
            ->exists();
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}