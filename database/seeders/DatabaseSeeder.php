<?php

namespace Database\Seeders;

use App\Models\Plan;
use App\Models\SuperAdmin;
use App\Models\Tenant;
use App\Services\SubscriptionService;
use App\Services\TenantProvisioningService;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Shared role definitions and subscription plans.
        $this->call(RoleSeeder::class);
        $this->call(ModuleSeeder::class);
        $this->call(PlanSeeder::class);

        // Platform super admin for /api/platform.
        SuperAdmin::firstOrCreate(
            ['email' => 'super@admin.test'],
            ['name' => 'Super Admin', 'password' => 'sheraian@1', 'is_active' => true],
        );

        // A demo tenant with an admin user for /api/v1 (skip if it exists).
        // It is created the way the platform creates every tenant: on a plan,
        // with the plan's trial and a paid month following it — so the Pro
        // modules are switched on, an invoice is on file, and the trial
        // banner and expiry flow can be seen without any setup.
        if (!Tenant::where('slug', 'demo')->exists()) {
            $tenant = app(TenantProvisioningService::class)->provision([
                'name' => 'Demo Restaurant',
                'slug' => 'demo',
                'admin_name' => 'Demo Admin',
                'admin_email' => 'demo@sheraian.test',
                'admin_password' => 'sheraian@1',
            ]);

            $pro = Plan::where('slug', 'pro')->firstOrFail();
            app(SubscriptionService::class)->assignPlan($tenant, $pro, [
                'billing_cycle' => 'monthly',
                'with_trial' => true,
                'with_paid' => true,
                'reason' => 'Demo seed',
            ]);
        }
    }
}
