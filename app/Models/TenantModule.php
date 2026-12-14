<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One module a tenant has. Most rows come from the plan and are re-synced
 * whenever a subscription starts; a `manual` row is a grant (or a revocation)
 * made by hand on the tenant's page and survives a plan change.
 *
 * Not tenant-scoped: platform code reads these with no tenant context.
 */
class TenantModule extends Model
{
    public const SOURCE_PLAN = 'plan';
    public const SOURCE_MANUAL = 'manual';

    protected $fillable = ['tenant_id', 'module_id', 'subscription_id', 'is_enabled', 'source', 'expires_at'];

    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
            'expires_at' => 'datetime',
        ];
    }

    public function module(): BelongsTo
    {
        return $this->belongsTo(Module::class);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /** Enabled, and not past its own expiry. */
    public function isLive(): bool
    {
        return $this->is_enabled && (! $this->expires_at || $this->expires_at->isFuture());
    }
}
