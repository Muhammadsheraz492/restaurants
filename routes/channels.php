<?php

use App\Models\Station;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return (int) $user->id === (int) $id;
});

/*
| A kitchen station's live ticket feed. A tenant user may only listen on their
| own tenant's stations, and only on a station that actually belongs to them.
| Authorized with the `user` (tenant) Sanctum guard — the SPA authenticates the
| websocket over Bearer token via POST /api/v1/broadcasting/auth.
*/
Broadcast::channel('tenant.{tenantId}.station.{stationId}', function ($user, $tenantId, $stationId) {
    if ((int) $user->tenant_id !== (int) $tenantId) {
        return false;
    }

    return Station::where('id', (int) $stationId)->exists();
}, ['guards' => ['user']]);
