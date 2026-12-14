<?php

use App\Support\SpaRoutes;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// The Vue SPA owns all client-side routing. Every non-API, non-asset path
// returns the app shell; Vue Router takes over from there. A path that is not
// one of its screens gets the same shell (which shows "page not found") with a
// real 404 status, so links, crawlers and monitors see it as missing.
Route::get('/{any?}', function (Request $request) {
    return response()->view('app', [], SpaRoutes::isScreen($request->path()) ? 200 : 404);
})->where('any', '^(?!api|up|horizon|telescope).*$');
