<?php

namespace Database\Seeders;

use App\Models\Module;
use App\Models\Plan;
use App\Models\PlanFeature;
use Illuminate\Database\Seeder;

/**
 * Three starting plans. Each names its optional modules (core ones come with
 * every plan) and its limits; null on a limit means unlimited.
 */
class PlanSeeder extends Seeder
{
    public function run(): void
    {
        $plans = [
            [
                'name' => 'Starter',
                'slug' => 'starter',
                'description' => 'Single branch, the till and the menu, tables and a kitchen screen.',
                'price' => 500000, // Rs 5,000.00 a month, in paisa
                'price_yearly' => 5000000, // Rs 50,000.00 — two months free
                'trial_days' => 14,
                'has_trial' => true,
                'sort_order' => 1,
                'limits' => ['max_branches' => 1, 'max_users' => 5, 'max_terminals' => 2],
                'modules' => ['tables', 'kitchen'],
            ],
            [
                'name' => 'Pro',
                'slug' => 'pro',
                'description' => 'Growing restaurants: delivery, customers, pricing, inventory and purchasing.',
                'price' => 1500000, // Rs 15,000.00
                'price_yearly' => 15000000,
                'trial_days' => 14,
                'has_trial' => true,
                'is_popular' => true,
                'sort_order' => 2,
                'limits' => ['max_branches' => 3, 'max_users' => 25, 'max_terminals' => 8],
                'modules' => ['tables', 'kitchen', 'delivery', 'customers', 'pricing', 'inventory', 'purchasing', 'multi_branch'],
            ],
            [
                'name' => 'Enterprise',
                'slug' => 'enterprise',
                'description' => 'Every module, unlimited scale.',
                'price' => 4000000, // Rs 40,000.00
                'price_yearly' => 40000000,
                'trial_days' => 0,
                'has_trial' => false,
                'sort_order' => 3,
                'limits' => ['max_branches' => null, 'max_users' => null, 'max_terminals' => null],
                'modules' => Module::where('is_core', false)->pluck('slug')->all(),
            ],
        ];

        foreach ($plans as $def) {
            $limits = $def['limits'];
            $modules = $def['modules'];
            unset($def['limits'], $def['modules']);

            $plan = Plan::firstOrCreate(['slug' => $def['slug']], $def + ['billing_period' => 'monthly']);
            if (! $plan->wasRecentlyCreated) {
                continue;
            }

            $plan->features()->delete();
            foreach ($limits as $key => $value) {
                $plan->features()->create([
                    'key' => $key,
                    'type' => PlanFeature::TYPE_LIMIT,
                    'value' => $value === null ? null : (string) $value,
                ]);
            }
            $plan->modules()->sync(Module::whereIn('slug', $modules)->pluck('id'));
        }
    }
}
