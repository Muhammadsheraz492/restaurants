<?php

namespace App\Providers;

use App\Models\SuperAdmin;
use Illuminate\Support\Facades\Gate;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\HorizonApplicationServiceProvider;

class HorizonServiceProvider extends HorizonApplicationServiceProvider
{
    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        parent::boot();

        // Horizon::routeSmsNotificationsTo('15556667777');
        // Horizon::routeMailNotificationsTo('example@example.com');
        // Horizon::routeSlackNotificationsTo('slack-webhook-url', '#channel');
    }

    /**
     * Only a platform super admin opens Horizon (SEC-001), in every
     * environment: Horizon's default also lets anyone in while APP_ENV is
     * "local", which left staging's dashboard open to the internet. The super
     * admin is signed in by AuthenticateHorizonSuperAdmin (config/horizon.php).
     */
    protected function authorization()
    {
        $this->gate();

        Horizon::auth(function ($request) {
            $admin = $request->attributes->get('horizon_admin');

            return $admin instanceof SuperAdmin && $admin->is_active;
        });
    }

    /** Nothing reaches Horizon through the web guard: no web user may view it. */
    protected function gate(): void
    {
        Gate::define('viewHorizon', fn ($user = null) => false);
    }
}