<?php

namespace App\Support;

use Spatie\Permission\PermissionRegistrar;

/**
 * Holds the current tenant id for the lifetime of a request or job.
 * Bound as a singleton. The TenantScope reads from here; middleware and
 * queued jobs set it. Use runAs() to execute a callback in a tenant context
 * (e.g. from the console or a listener) without leaking state.
 *
 * It is also the one place that tells spatie/laravel-permission which tenant
 * we are in. Roles are tenant-owned (spatie "teams" mode keyed on tenant_id),
 * so setting the tenant here scopes every role lookup and assignment for the
 * rest of the request — there is no second place to remember.
 */
class TenantContext
{
    protected ?int $tenantId = null;

    public function id(): ?int
    {
        return $this->tenantId;
    }

    public function has(): bool
    {
        return $this->tenantId !== null;
    }

    public function set(?int $tenantId): void
    {
        $this->tenantId = $tenantId;
        $this->syncPermissionTeam();
    }

    public function forget(): void
    {
        $this->tenantId = null;
        $this->syncPermissionTeam();
    }

    /**
     * Run a callback scoped to a given tenant, restoring the previous
     * context afterwards.
     */
    public function runAs(?int $tenantId, callable $callback): mixed
    {
        $previous = $this->tenantId;
        $this->set($tenantId);

        try {
            return $callback();
        } finally {
            $this->set($previous);
        }
    }

    /**
     * Push the tenant id into spatie as the permissions "team".
     *
     * Note we deliberately do NOT flush spatie's cache here. That cache holds
     * the permission catalogue itself, which is global and identical for every
     * tenant; the tenant filter is applied when roles are resolved. Flushing on
     * every request would wipe a shared Redis key for all tenants at once.
     */
    protected function syncPermissionTeam(): void
    {
        if (! app()->bound(PermissionRegistrar::class)) {
            return;
        }

        app(PermissionRegistrar::class)->setPermissionsTeamId($this->tenantId);
    }
}
