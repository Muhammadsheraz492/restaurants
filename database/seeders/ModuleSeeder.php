<?php

namespace Database\Seeders;

use App\Models\Module;
use Illuminate\Database\Seeder;

/**
 * The modules a plan is built from, from config/billing.php. Idempotent:
 * re-running updates names and descriptions and adds anything new, and
 * retires (deactivates) a module that has been dropped from the config, so
 * plans and tenants that still reference it keep their history.
 */
class ModuleSeeder extends Seeder
{
    public function run(): void
    {
        $seen = [];

        foreach ((array) config('billing.modules') as $i => $m) {
            $seen[] = $m['slug'];
            Module::updateOrCreate(['slug' => $m['slug']], [
                'name' => $m['name'],
                'description' => $m['description'] ?? null,
                'is_core' => (bool) ($m['core'] ?? false),
                'icon' => $m['icon'] ?? null,
                'sort_order' => $i,
                'is_active' => true,
            ]);
        }

        Module::whereNotIn('slug', $seen)->update(['is_active' => false]);
    }
}
