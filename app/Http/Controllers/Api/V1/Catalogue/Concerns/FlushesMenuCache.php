<?php

namespace App\Http\Controllers\Api\V1\Catalogue\Concerns;

use App\Services\MenuService;
use App\Support\TenantContext;

trait FlushesMenuCache
{
    /** Invalidate the cached GET /menu payload for the current tenant. */
    protected function flushMenu(): void
    {
        $tenantId = app(TenantContext::class)->id();
        if ($tenantId !== null) {
            app(MenuService::class)->flush($tenantId);
        }
    }
}
