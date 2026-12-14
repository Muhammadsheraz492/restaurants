<?php

namespace App\Console\Commands;

use App\Models\Module;
use App\Models\Tenant;
use App\Services\FeatureService;
use App\Services\ModuleService;
use Database\Seeders\ModuleSeeder;
use Illuminate\Console\Command;

/**
 * Bring the `modules` table in line with config/billing.php, then re-sync
 * every tenant's modules from its current plan. Run after deploying a config
 * change, or once on an install that predates modules.
 */
class SyncModules extends Command
{
    protected $signature = 'modules:sync {--tenants : Also re-sync every tenant\'s modules from its current plan}';

    protected $description = 'Seed/update plan modules from config and optionally re-sync tenants';

    public function handle(ModuleService $modules, FeatureService $features): int
    {
        $before = Module::count();
        (new ModuleSeeder)->run();
        $after = Module::count();

        $this->info(sprintf('Modules: %d on file (%d added). %d active.', $after, $after - $before, Module::where('is_active', true)->count()));
        foreach (Module::ordered()->get() as $m) {
            $this->line(sprintf('  %-14s %-24s %s', $m->slug, $m->name, $m->is_core ? 'core' : ($m->is_active ? 'add-on' : 'retired')));
        }

        if (! $this->option('tenants')) {
            return self::SUCCESS;
        }

        $synced = 0;
        Tenant::withTrashed()->orderBy('id')->each(function (Tenant $tenant) use ($modules, $features, &$synced) {
            $sub = $tenant->currentSubscription();
            if ($sub?->plan) {
                $modules->syncForPlan($tenant, $sub->plan, $sub);
            } else {
                $modules->grantAll($tenant);
            }
            $features->flush($tenant->id);
            $synced++;
        });
        $this->info("Re-synced modules for {$synced} tenant(s).");

        return self::SUCCESS;
    }
}
