<?php

namespace Database\Seeders;

use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Creates an isolated, five-year-old restaurant for reporting and UI testing.
 *
 * This is intentionally a separate seeder. It is not called by DatabaseSeeder,
 * because it creates thousands of rows and should never run during a normal
 * production deploy.
 *
 * Run:
 *   php artisan db:seed --class=FiveYearSystemSeeder
 */
class FiveYearSystemSeeder extends Seeder
{
    private string $targetSlug = 'demo';
    private int $tenantId;
    private array $branches = [];
    private array $users = [];
    private array $customers = [];
    private array $customerAddresses = [];
    private array $variants = [];
    private array $menuItems = [];
    private array $inventoryItems = [];
    private array $units = [];
    private array $paymentMethods = [];
    private array $tables = [];
    private array $stations = [];
    private array $registerSessions = [];
    private array $accounts = [];
    private array $suppliers = [];
    private Carbon $start;
    private Carbon $end;

    public function run(): void
    {
        $target = DB::table('tenants')->where('slug', $this->targetSlug)->first();
        if ($target && DB::table('settings')->where('tenant_id', $target->id)->where('key', 'history_historical_seed_five_year_v1')->exists()) {
            $this->command?->warn($this->targetSlug.' already has the five-year dataset; no rows were added.');
            return;
        }

        $this->start = now()->subYears(5)->startOfDay();
        $this->end = now()->endOfDay();

        DB::transaction(function (): void {
            $this->createTenant();
            $this->createBillingHistory();
            $this->createPeopleAndSettings();
            $this->createCatalogue();
            $this->createPricingAndCombos();
            $this->createCustomersAndDelivery();
            $this->createSuppliersAndPurchasing();
            $this->createRoomsAndKitchen();
            $this->createStaffAndBooks();
            $this->createHistoricalSales();
            $this->createStockAdjustments();
            $this->createFiscalAndApprovals();
        });

        $this->command?->info('Five-year historical dataset created.');
        $this->command?->info('Tenant slug: '.$this->targetSlug);
        $this->command?->info('Rows created: ' . $this->rowCount());
    }

    private function createTenant(): void
    {
        $existing = DB::table('tenants')->where('slug', $this->targetSlug)->first();
        if ($existing) {
            $this->tenantId = (int) $existing->id;
            $this->branches = DB::table('branches')->where('tenant_id', $this->tenantId)->orderBy('id')->pluck('id')->all();
            $this->users = DB::table('users')->where('tenant_id', $this->tenantId)->orderBy('id')->pluck('id')->all();
            for ($i = count($this->branches); $i < 3; $i++) {
                $this->branches[] = $this->id('branches', $this->stamp($this->start->copy()->addDays(4 + $i)) + [
                    'tenant_id' => $this->tenantId,
                    'name' => 'Historical Branch '.($i + 1),
                    'code' => 'HBR'.($i + 1),
                    'address' => ($i + 1).' Historical Restaurant Avenue',
                    'phone' => '+92 300 55510'.($i + 1),
                    'is_active' => true,
                ]);
            }
            return;
        }

        $created = $this->stamp($this->start->copy()->addDays(3));
        $this->tenantId = $this->id('tenants', $created + [
            'name' => 'Five Year Bistro',
            'slug' => $this->targetSlug,
            'status' => 'active',
            'trial_ends_at' => null,
            'suspended_at' => null,
            'suspension_reason' => null,
        ]);

        foreach (['Main Branch', 'Garden Branch', 'Mall Branch'] as $i => $name) {
            $this->branches[] = $this->id('branches', $this->stamp($this->start->copy()->addDays(4 + $i)) + [
                'tenant_id' => $this->tenantId,
                'name' => $name,
                'code' => 'HBR' . ($i + 1),
                'address' => ($i + 1) . ' Restaurant Avenue, Lahore',
                'phone' => '+92 300 55500' . ($i + 1),
                'is_active' => true,
            ]);
        }

        $planId = DB::table('plans')->where('slug', 'enterprise')->value('id')
            ?: DB::table('plans')->orderBy('id')->value('id');
        $subscriptionDate = $this->start->copy()->addDays(5);
        $currentStart = now()->subDays(30);
        $currentEnd = now()->addDays(30);
        $subscriptionId = $this->id('subscriptions', $this->stamp($subscriptionDate) + [
            'tenant_id' => $this->tenantId,
            'plan_id' => $planId,
            'code' => 'SUB-FIVEYEAR-'.$this->tenantId,
            'status' => 'active',
            'billing_cycle' => 'monthly',
            'price' => (int) (DB::table('plans')->where('id', $planId)->value('price') ?: 4000000),
            'started_at' => $subscriptionDate,
            'trial_ends_at' => null,
            'current_period_start' => $currentStart,
            'current_period_end' => $currentEnd,
            'grace_ends_at' => null,
            'cancelled_at' => null,
            'expired_at' => null,
            'cancellation_reason' => null,
            'created_by' => null,
        ]);

        $moduleRows = collect(DB::table('modules')->pluck('id'))->map(fn($moduleId) => [
            'tenant_id' => $this->tenantId,
            'module_id' => $moduleId,
            'subscription_id' => $subscriptionId,
            'is_enabled' => true,
            'source' => 'plan',
            'expires_at' => null,
            ...$this->stamp($subscriptionDate),
        ])->all();
        DB::table('tenant_modules')->insertOrIgnore($moduleRows);
        foreach ($moduleRows as $moduleRow) {
            DB::table('tenant_modules')
                ->where('tenant_id', $this->tenantId)
                ->where('module_id', $moduleRow['module_id'])
                ->update(['subscription_id' => $subscriptionId, 'is_enabled' => true]);
        }
    }

    private function createBillingHistory(): void
    {
        $planIds = DB::table('plans')->orderBy('id')->pluck('id')->all();
        $planId = $planIds[count($planIds) - 1] ?? null;
        $subscriptionId = DB::table('subscriptions')->where('tenant_id', $this->tenantId)->value('id');

        $rows = [];
        for ($month = 0; $month < 60; $month++) {
            $periodStart = $this->start->copy()->addMonths($month);
            $periodEnd = $periodStart->copy()->addMonth();
            $rows[] = $this->stamp($periodStart) + [
                'tenant_id' => $this->tenantId,
                'subscription_id' => $subscriptionId,
                'plan_id' => $planId,
                'number' => 'INV-FIVE-'.$this->tenantId.'-' . $periodStart->format('Ym'),
                'amount' => 4000000,
                'status' => 'paid',
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
                'issued_at' => $periodStart,
                'due_at' => $periodStart,
                'paid_at' => $periodStart->copy()->addDays(2),
            ];
        }
        $this->insertRows('subscription_invoices', $rows);

        $this->id('plan_changes', $this->stamp($this->start->copy()->addDays(5)) + [
            'tenant_id' => $this->tenantId,
            'subscription_id' => $subscriptionId,
            'from_plan_id' => null,
            'to_plan_id' => $planId,
            'changed_by' => null,
            'reason' => 'Initial five-year historical subscription',
            'effective_at' => $this->start->copy()->addDays(5),
        ]);
    }

    private function createPeopleAndSettings(): void
    {
        $password = Hash::make('password');
        $names = ['Adeel Khan', 'Sara Ahmed', 'Bilal Raza', 'Hina Malik', 'Omar Shah', 'Nadia Iqbal', 'Usman Tariq', 'Maham Noor', 'Hamza Ali', 'Ayesha Zafar', 'Danish Aslam', 'Iqra Javed', 'Fahad Sheikh', 'Mariam Butt', 'Waqas Latif', 'Sana Faisal', 'Talha Mir', 'Mehwish Akram', 'Rizwan Haider', 'Anum Saleem'];

        foreach ($names as $i => $name) {
            $this->users[] = $this->id('users', $this->stamp($this->start->copy()->addDays(10 + $i)) + [
                'tenant_id' => $this->tenantId,
                'branch_id' => $this->branches[$i % count($this->branches)],
                'name' => $name,
                'email' => 'history' . ($i + 1) . '@five-year.test',
                'phone' => '+92 301 700' . str_pad((string) ($i + 1), 3, '0', STR_PAD_LEFT),
                'email_verified_at' => $this->start->copy()->addDays(10 + $i),
                'password' => $password,
                'manager_pin' => null,
                'is_active' => true,
                'remember_token' => null,
            ]);
        }

        $settings = [
            ['key' => 'historical_seed_five_year_v1', 'value' => '1'],
            ['key' => 'restaurant_name', 'value' => 'Five Year Bistro'],
            ['key' => 'currency', 'value' => 'PKR'],
            ['key' => 'timezone', 'value' => 'Asia/Karachi'],
            ['key' => 'receipt_footer', 'value' => 'Thank you for visiting Five Year Bistro'],
            ['key' => 'order_number_start', 'value' => '10001'],
            ['key' => 'business_phone', 'value' => '+92 300 5550000'],
            ['key' => 'business_email', 'value' => 'hello@five-year.test'],
            ['key' => 'tax_registration', 'value' => 'STRN-FIVE-2021'],
            ['key' => 'default_order_type', 'value' => 'dine_in'],
            ['key' => 'fiscal_environment', 'value' => 'sandbox'],
        ];
        $this->insertRows('settings', array_map(fn($setting) => $this->stamp($this->start->copy()->addDays(15)) + [
            'tenant_id' => $this->tenantId,
            'branch_id' => $this->branches[0],
            'key' => 'history_'.$setting['key'],
            'value' => json_encode($setting['value']),
        ], $settings));
    }

    private function createCatalogue(): void
    {
        $units = [
            ['name' => 'Kilogram', 'code' => 'kg', 'dimension' => 'mass', 'is_base' => true],
            ['name' => 'Gram', 'code' => 'g', 'dimension' => 'mass', 'is_base' => false],
            ['name' => 'Litre', 'code' => 'l', 'dimension' => 'volume', 'is_base' => true],
            ['name' => 'Millilitre', 'code' => 'ml', 'dimension' => 'volume', 'is_base' => false],
            ['name' => 'Piece', 'code' => 'pc', 'dimension' => 'count', 'is_base' => true],
            ['name' => 'Pack', 'code' => 'pack', 'dimension' => 'count', 'is_base' => false],
            ['name' => 'Bottle', 'code' => 'btl', 'dimension' => 'count', 'is_base' => false],
            ['name' => 'Tray', 'code' => 'tray', 'dimension' => 'count', 'is_base' => false],
        ];
        foreach ($units as $unit) {
            $this->units[$unit['code']] = $this->id('units', $this->stamp($this->start->copy()->addDays(20)) + ['tenant_id' => $this->tenantId] + $unit);
        }
        DB::table('units')->where('id', $this->units['g'])->update(['base_unit_id' => $this->units['kg'], 'conversion_factor' => 0.001]);
        DB::table('units')->where('id', $this->units['ml'])->update(['base_unit_id' => $this->units['l'], 'conversion_factor' => 0.001]);
        DB::table('units')->where('id', $this->units['pack'])->update(['base_unit_id' => $this->units['pc'], 'conversion_factor' => 6]);
        DB::table('units')->where('id', $this->units['btl'])->update(['base_unit_id' => $this->units['pc'], 'conversion_factor' => 1]);
        DB::table('units')->where('id', $this->units['tray'])->update(['base_unit_id' => $this->units['pc'], 'conversion_factor' => 12]);

        $categories = [];
        foreach (['Starters', 'Main Course', 'Pizza', 'Burgers', 'Pasta', 'Rice', 'Desserts', 'Hot Drinks', 'Cold Drinks', 'Breakfast', 'Sides', 'Kids Menu'] as $i => $name) {
            $categories[] = $this->id('categories', $this->stamp($this->start->copy()->addDays(25 + $i)) + [
                'tenant_id' => $this->tenantId,
                'parent_id' => null,
                'name' => $name,
                'sort_order' => $i,
                'is_active' => true,
            ]);
        }
        $taxIds = [];
        foreach ([0, 5, 16] as $i => $rate) {
            $taxIds[] = $this->id('taxes', $this->stamp($this->start->copy()->addDays(40 + $i)) + [
                'tenant_id' => $this->tenantId,
                'name' => $rate === 0 ? 'Zero Rated' : 'Sales Tax ' . $rate . '%',
                'rate' => $rate,
                'is_inclusive' => false,
                'is_active' => true,
            ]);
        }

        for ($i = 0; $i < 60; $i++) {
            $date = $this->start->copy()->addDays(50 + $i);
            $unit = $i % 3 === 0 ? 'kg' : ($i % 3 === 1 ? 'l' : 'pc');
            $this->inventoryItems[] = $this->id('inventory_items', $this->stamp($date) + [
                'tenant_id' => $this->tenantId,
                'category_id' => $categories[$i % count($categories)],
                'base_unit_id' => $this->units[$unit],
                'name' => ['Tomato', 'Chicken Breast', 'Mozzarella', 'Basmati Rice', 'Cooking Oil', 'Flour', 'Coffee Beans', 'Cola'][$i % 8] . ' ' . ($i + 1),
                'sku' => 'RAW-FIVE-' . str_pad((string) ($i + 1), 4, '0', STR_PAD_LEFT),
                'cost_per_base_unit' => 180 + ($i * 7),
                'on_hand_base' => 100 + ($i * 3),
                'reorder_level_base' => 20,
                'track_expiry' => $i % 2 === 0,
                'allow_negative' => true,
                'is_active' => true,
            ]);
        }

        for ($i = 0; $i < 80; $i++) {
            $date = $this->start->copy()->addDays(70 + $i);
            $menuId = $this->id('menu_items', $this->stamp($date) + [
                'tenant_id' => $this->tenantId,
                'category_id' => $categories[$i % count($categories)],
                'tax_id' => $taxIds[$i % count($taxIds)],
                'name' => ['Classic Chicken', 'Smoky Beef', 'Garden Pasta', 'Cheese Pizza', 'Grilled Sandwich', 'Mango Shake', 'Bistro Platter', 'Chocolate Cake'][$i % 8] . ' ' . ($i + 1),
                'description' => 'Historical menu item generated for five-year reporting.',
                'sku' => 'MENU-FIVE-' . str_pad((string) ($i + 1), 4, '0', STR_PAD_LEFT),
                'image' => null,
                'linked_inventory_item_id' => $this->inventoryItems[$i % count($this->inventoryItems)],
                'is_active' => true,
                'is_available' => true,
                'allows_half_and_half' => $i % 10 === 0,
                'sort_order' => $i,
            ]);
            $this->menuItems[] = $menuId;
            $this->variants[] = $this->id('menu_item_variants', $this->stamp($date) + [
                'tenant_id' => $this->tenantId,
                'menu_item_id' => $menuId,
                'name' => 'Regular',
                'price' => 45000 + (($i % 12) * 5000),
                'sku' => 'VAR-FIVE-' . str_pad((string) ($i + 1), 4, '0', STR_PAD_LEFT),
                'is_default' => true,
                'is_active' => true,
                'sort_order' => 0,
            ]);
            $this->variants[] = $this->id('menu_item_variants', $this->stamp($date) + [
                'tenant_id' => $this->tenantId,
                'menu_item_id' => $menuId,
                'name' => 'Large',
                'price' => 65000 + (($i % 12) * 5000),
                'sku' => 'VAR-FIVE-L-' . str_pad((string) ($i + 1), 4, '0', STR_PAD_LEFT),
                'is_default' => false,
                'is_active' => true,
                'sort_order' => 1,
            ]);
        }

        $modifierGroups = [];
        for ($i = 0; $i < 8; $i++) {
            $modifierGroups[] = $this->id('modifier_groups', $this->stamp($this->start->copy()->addDays(160 + $i)) + [
                'tenant_id' => $this->tenantId,
                'name' => ['Extra Toppings', 'Sauce Choice', 'Drink Upgrade', 'Spice Level'][$i % 4] . ' ' . ($i + 1),
                'selection_type' => $i % 2 ? 'multiple' : 'single',
                'is_active' => true,
            ]);
        }
        foreach ($modifierGroups as $i => $groupId) {
            for ($j = 0; $j < 4; $j++) {
                $this->id('modifiers', $this->stamp($this->start->copy()->addDays(170 + $i)) + [
                    'tenant_id' => $this->tenantId,
                    'modifier_group_id' => $groupId,
                    'name' => ['Extra Cheese', 'No Onion', 'Jalapeno', 'Large Size'][$j],
                    'price_delta' => $j === 0 ? 10000 : 0,
                    'is_default' => $j === 1,
                    'is_active' => true,
                    'sort_order' => $j,
                ]);
            }
        }
        foreach ($this->menuItems as $i => $menuId) {
            if ($i % 2 === 0) {
                $this->insertRows('menu_item_modifier_group', [$this->stamp($this->start->copy()->addDays(180 + $i)) + [
                    'tenant_id' => $this->tenantId,
                    'menu_item_id' => $menuId,
                    'modifier_group_id' => $modifierGroups[$i % count($modifierGroups)],
                    'min_selections' => 0,
                    'max_selections' => 2,
                    'is_required' => false,
                    'sort_order' => 0,
                ]]);
            }
        }

        foreach ($this->variants as $i => $variantId) {
            $recipeId = $this->id('recipes', $this->stamp($this->start->copy()->addDays(190 + ($i % 20))) + [
                'tenant_id' => $this->tenantId,
                'recipeable_type' => 'App\\Models\\MenuItemVariant',
                'recipeable_id' => $variantId,
                'notes' => 'Historical standard recipe',
            ]);
            $this->id('recipe_lines', $this->stamp($this->start->copy()->addDays(190 + ($i % 20))) + [
                'tenant_id' => $this->tenantId,
                'recipe_id' => $recipeId,
                'inventory_item_id' => $this->inventoryItems[$i % count($this->inventoryItems)],
                'unit_id' => $this->units['kg'],
                'quantity' => 0.15,
                'quantity_base' => 0.15,
                'waste_pct' => 3,
            ]);
        }
    }

    private function createPricingAndCombos(): void
    {
        $categoryIds = DB::table('categories')->where('tenant_id', $this->tenantId)->orderBy('id')->pluck('id')->all();
        $taxIds = DB::table('taxes')->where('tenant_id', $this->tenantId)->orderBy('id')->pluck('id')->all();
        $ruleIds = [];
        for ($i = 0; $i < 8; $i++) {
            $ruleIds[] = $this->id('price_rules', $this->stamp($this->start->copy()->addDays(200 + $i)) + [
                'tenant_id' => $this->tenantId,
                'name' => ['Lunch Deal', 'Weekend Special', 'Student Discount', 'Happy Hour'][$i % 4] . ' ' . ($i + 1),
                'code' => 'PROMO-FIVE-' . ($i + 1),
                'description' => 'Historical promotion for reporting.',
                'scope' => $i % 2 ? 'order' : 'item',
                'target_type' => $i % 2 ? null : 'category',
                'target_id' => $i % 2 ? null : (($i % 12) + 1),
                'discount_type' => 'percent',
                'discount_value' => 5 + ($i % 4) * 5,
                'priority' => $i + 1,
                'stackable' => false,
                'is_active' => true,
            ]);
            $this->id('price_rule_conditions', $this->stamp($this->start->copy()->addDays(200 + $i)) + [
                'tenant_id' => $this->tenantId,
                'price_rule_id' => $ruleIds[$i],
                'type' => $i % 2 ? 'order_type' : 'day_of_week',
                'payload' => json_encode($i % 2 ? ['types' => ['dine_in', 'takeaway']] : ['days' => [5, 6, 7]]),
            ]);
        }

        for ($i = 0; $i < 8; $i++) {
            $comboId = $this->id('combos', $this->stamp($this->start->copy()->addDays(215 + $i)) + [
                'tenant_id' => $this->tenantId,
                'category_id' => $categoryIds[$i % count($categoryIds)],
                'tax_id' => $taxIds[0] ?? null,
                'name' => 'Family Combo ' . ($i + 1),
                'code' => 'COMBO-FIVE-' . ($i + 1),
                'description' => 'Historical fixed-price meal deal.',
                'price' => 180000 + ($i * 10000),
                'is_active' => true,
                'sort_order' => $i,
            ]);
            for ($j = 0; $j < 2; $j++) {
                $slotId = $this->id('combo_slots', $this->stamp($this->start->copy()->addDays(215 + $i)) + [
                    'tenant_id' => $this->tenantId,
                    'combo_id' => $comboId,
                    'name' => $j === 0 ? 'Main choice' : 'Drink choice',
                    'min_choices' => 1,
                    'max_choices' => 1,
                    'sort_order' => $j,
                ]);
                foreach (array_slice($this->variants, ($i * 2) % count($this->variants), 2) as $k => $variantId) {
                    $this->id('combo_slot_options', $this->stamp($this->start->copy()->addDays(215 + $i)) + [
                        'tenant_id' => $this->tenantId,
                        'combo_slot_id' => $slotId,
                        'menu_item_variant_id' => $variantId,
                        'price_delta' => $k * 10000,
                        'sort_order' => $k,
                    ]);
                }
            }
        }
    }

    private function createCustomersAndDelivery(): void
    {
        $zones = [];
        foreach (['Central', 'Gulberg', 'DHA', 'Model Town', 'Johar Town', 'Cantt', 'Garden Town', 'Wapda Town'] as $i => $name) {
            $zones[] = $this->id('delivery_zones', $this->stamp($this->start->copy()->addDays(210 + $i)) + [
                'tenant_id' => $this->tenantId,
                'name' => $name,
                'code' => 'Z' . ($i + 1),
                'delivery_fee' => 15000 + ($i * 1000),
                'min_order' => 50000,
                'eta_minutes' => 35 + ($i * 3),
                'is_active' => true,
                'sort_order' => $i,
            ]);
        }

        for ($i = 0; $i < 250; $i++) {
            $date = $this->start->copy()->addDays(220 + ($i % 1700));
            $customerId = $this->id('customers', $this->stamp($date) + [
                'tenant_id' => $this->tenantId,
                'phone' => '+92 32' . str_pad((string) ($i + 100000), 8, '0', STR_PAD_LEFT),
                'name' => ['Ali Raza', 'Sana Khan', 'Hamza Ahmed', 'Nimra Shah', 'Usman Malik'][$i % 5] . ' ' . ($i + 1),
                'email' => 'customer' . ($i + 1) . '@five-year.test',
                'notes' => $i % 7 === 0 ? 'Prefers less spicy food' : null,
                'is_active' => true,
                'orders_count' => 0,
                'total_spend' => 0,
                'first_order_at' => null,
                'last_order_at' => null,
            ]);
            $this->customers[] = $customerId;
            $this->customerAddresses[] = $this->id('customer_addresses', $this->stamp($date) + [
                'tenant_id' => $this->tenantId,
                'customer_id' => $customerId,
                'delivery_zone_id' => $zones[$i % count($zones)],
                'label' => 'Home',
                'line1' => ($i + 1) . ' Main Street',
                'line2' => null,
                'area' => ['Gulberg', 'DHA', 'Model Town'][$i % 3],
                'city' => 'Lahore',
                'directions' => 'Near the main market',
                'is_default' => true,
            ]);
            $accountId = $this->id('loyalty_accounts', $this->stamp($date) + [
                'tenant_id' => $this->tenantId,
                'customer_id' => $customerId,
                'points_balance' => 0,
                'lifetime_points' => 0,
            ]);
            $this->customers[$i] = ['id' => $customerId, 'loyalty' => $accountId];
        }

        foreach (['Cash', 'Card', 'Bank Transfer', 'JazzCash', 'Easypaisa'] as $i => $name) {
            $this->paymentMethods[] = $this->id('payment_methods', $this->stamp($this->start->copy()->addDays(230 + $i)) + [
                'tenant_id' => $this->tenantId,
                'name' => $name,
                'code' => Str::lower(str_replace(' ', '_', $name)),
                'opens_drawer' => $i === 0,
                'is_active' => true,
                'sort_order' => $i,
            ]);
        }

        for ($i = 0; $i < 10; $i++) {
            $this->id('riders', $this->stamp($this->start->copy()->addDays(240 + $i)) + [
                'tenant_id' => $this->tenantId,
                'user_id' => $this->users[$i],
                'name' => 'Rider ' . ($i + 1),
                'phone' => '+92 333 700' . str_pad((string) $i, 3, '0', STR_PAD_LEFT),
                'vehicle' => $i % 2 ? 'Motorcycle' : 'Car',
                'float_amount' => 0,
                'is_active' => true,
            ]);
        }
    }

    private function createSuppliersAndPurchasing(): void
    {
        for ($i = 0; $i < 15; $i++) {
            $this->suppliers[] = $this->id('suppliers', $this->stamp($this->start->copy()->addDays(260 + $i)) + [
                'tenant_id' => $this->tenantId,
                'name' => ['Fresh Foods', 'Metro Wholesale', 'Beverage World', 'Punjab Produce', 'Kitchen Mart'][$i % 5] . ' ' . ($i + 1),
                'code' => 'SUP-FIVE-' . ($i + 1),
                'contact_name' => 'Supplier Contact ' . ($i + 1),
                'phone' => '+92 300 800' . str_pad((string) $i, 3, '0', STR_PAD_LEFT),
                'mobile' => null,
                'email' => 'supplier' . ($i + 1) . '@five-year.test',
                'website' => null,
                'address' => 'Industrial Area, Lahore',
                'city' => 'Lahore',
                'state' => 'Punjab',
                'postal_code' => '54000',
                'country' => 'Pakistan',
                'tax_number' => null,
                'payment_terms_days' => 30,
                'credit_limit' => 50000000,
                'opening_balance' => 0,
                'opening_balance_date' => null,
                'opening_balance_posted_at' => null,
                'current_balance' => 0,
                'bank_name' => null,
                'bank_branch' => null,
                'bank_account_title' => null,
                'bank_account_number' => null,
                'bank_iban' => null,
                'notes' => null,
                'is_active' => true,
            ]);
        }

        for ($i = 0; $i < 60; $i++) {
            $date = $this->start->copy()->addDays(280 + (($i * 29) % 1700));
            $supplierId = $this->suppliers[$i % count($this->suppliers)];
            $poId = $this->id('purchase_orders', $this->stamp($date) + [
                'tenant_id' => $this->tenantId,
                'branch_id' => $this->branches[$i % count($this->branches)],
                'supplier_id' => $supplierId,
                'number' => 'PO-FIVE-' . str_pad((string) ($i + 1), 5, '0', STR_PAD_LEFT),
                'reference' => 'HIST-' . $date->format('Ymd'),
                'status' => 'received',
                'expected_at' => $date->toDateString(),
                'notes' => 'Historical purchase order',
                'subtotal' => 180000 + ($i * 2500),
                'tax_total' => 28800,
                'total' => 208800 + ($i * 2500),
                'confirmed_at' => $date,
                'confirmed_by' => $this->users[0],
                'completed_at' => $date->copy()->addDays(2),
                'cancelled_at' => null,
                'cancelled_by' => null,
                'cancel_reason' => null,
                'created_by' => $this->users[$i % count($this->users)],
            ]);
            $lineIds = [];
            for ($j = 0; $j < 3; $j++) {
                $item = $this->inventoryItems[($i * 3 + $j) % count($this->inventoryItems)];
                $quantity = 10 + $j;
                $lineIds[] = $this->id('purchase_order_lines', $this->stamp($date) + [
                    'tenant_id' => $this->tenantId,
                    'purchase_order_id' => $poId,
                    'inventory_item_id' => $item,
                    'unit_id' => $this->units['kg'],
                    'quantity' => $quantity,
                    'quantity_base' => $quantity,
                    'expiry_date' => $date->copy()->addMonths(3)->toDateString(),
                    'unit_price' => 6000 + ($j * 500),
                    'line_total' => ($quantity * (6000 + ($j * 500))),
                    'tax_rate' => 16,
                    'tax_amount' => 9600,
                    'received_quantity_base' => $quantity,
                ]);
            }
            $receiptId = $this->id('goods_receipts', $this->stamp($date->copy()->addDays(2)) + [
                'tenant_id' => $this->tenantId,
                'branch_id' => $this->branches[$i % count($this->branches)],
                'supplier_id' => $supplierId,
                'purchase_order_id' => $poId,
                'number' => 'GRN-FIVE-' . str_pad((string) ($i + 1), 5, '0', STR_PAD_LEFT),
                'reference' => 'DN-' . $date->format('Ymd') . '-' . $i,
                'received_at' => $date->copy()->addDays(2)->toDateString(),
                'business_date' => $date->copy()->addDays(2)->toDateString(),
                'notes' => null,
                'subtotal' => 180000 + ($i * 2500),
                'tax_total' => 28800,
                'total' => 208800 + ($i * 2500),
                'due_date' => $date->copy()->addDays(32)->toDateString(),
                'created_by' => $this->users[$i % count($this->users)],
            ]);
            foreach ($lineIds as $j => $lineId) {
                $item = $this->inventoryItems[($i * 3 + $j) % count($this->inventoryItems)];
                $this->id('goods_receipt_lines', $this->stamp($date->copy()->addDays(2)) + [
                    'tenant_id' => $this->tenantId,
                    'goods_receipt_id' => $receiptId,
                    'purchase_order_line_id' => $lineId,
                    'inventory_item_id' => $item,
                    'unit_id' => $this->units['kg'],
                    'quantity' => 10 + $j,
                    'quantity_base' => 10 + $j,
                    'expiry_date' => $date->copy()->addMonths(3)->toDateString(),
                    'unit_price' => 6000 + ($j * 500),
                    'line_total' => (10 + $j) * (6000 + ($j * 500)),
                    'tax_rate' => 16,
                    'tax_amount' => 9600,
                    'unit_cost_base' => 6000 + ($j * 500),
                    'selling_price' => null,
                    'returned_quantity_base' => 0,
                ]);
            }
        }

        for ($i = 0; $i < 20; $i++) {
            $date = $this->start->copy()->addDays(300 + ($i * 70));
            $supplierId = $this->suppliers[$i % count($this->suppliers)];
            $paymentId = $this->id('supplier_payments', $this->stamp($date) + [
                'tenant_id' => $this->tenantId,
                'branch_id' => $this->branches[$i % count($this->branches)],
                'supplier_id' => $supplierId,
                'number' => 'SP-FIVE-' . str_pad((string) ($i + 1), 4, '0', STR_PAD_LEFT),
                'paid_at' => $date->toDateString(),
                'amount' => 85000 + ($i * 2000),
                'method' => $i % 2 ? 'bank' : 'cash',
                'reference' => 'SETTLE-' . $i,
                'bank_name' => $i % 2 ? 'Historical Bank' : null,
                'cheque_number' => null,
                'cheque_date' => null,
                'notes' => 'Historical supplier settlement',
                'created_by' => $this->users[$i % count($this->users)],
            ]);
            $this->id('supplier_transactions', $this->stamp($date) + [
                'tenant_id' => $this->tenantId,
                'branch_id' => $this->branches[$i % count($this->branches)],
                'supplier_id' => $supplierId,
                'purchase_order_id' => null,
                'type' => 'debit',
                'event' => 'payment',
                'amount' => 85000 + ($i * 2000),
                'balance_after' => 300000 + ($i * 1000),
                'source_type' => 'SupplierPayment',
                'source_id' => (string) $paymentId,
                'reference' => 'SP-FIVE-' . str_pad((string) ($i + 1), 4, '0', STR_PAD_LEFT),
                'journal_reference' => 'SP-JE-FIVE-' . $i,
                'transaction_date' => $date->toDateString(),
                'note' => 'Historical supplier payment',
                'created_by' => $this->users[$i % count($this->users)],
            ]);
        }

        for ($i = 0; $i < 6; $i++) {
            $date = $this->start->copy()->addDays(700 + ($i * 150));
            $returnId = $this->id('purchase_returns', $this->stamp($date) + [
                'tenant_id' => $this->tenantId,
                'branch_id' => $this->branches[$i % count($this->branches)],
                'supplier_id' => $this->suppliers[$i % count($this->suppliers)],
                'number' => 'PR-FIVE-' . ($i + 1),
                'returned_at' => $date->toDateString(),
                'business_date' => $date->toDateString(),
                'status' => 'confirmed',
                'reason' => 'quality',
                'notes' => 'Historical damaged stock return',
                'subtotal' => 12000,
                'tax_total' => 1920,
                'total' => 13920,
                'created_by' => $this->users[$i],
                'confirmed_by' => $this->users[0],
                'confirmed_at' => $date->copy()->addHours(2),
            ]);
            $receiptLineId = DB::table('goods_receipt_lines')->where('tenant_id', $this->tenantId)->orderBy('id')->offset($i)->value('id');
            $this->id('purchase_return_lines', $this->stamp($date) + [
                'tenant_id' => $this->tenantId,
                'purchase_return_id' => $returnId,
                'goods_receipt_line_id' => $receiptLineId,
                'inventory_item_id' => $this->inventoryItems[$i],
                'unit_id' => $this->units['kg'],
                'quantity' => 1,
                'quantity_base' => 1,
                'unit_price' => 12000,
                'line_total' => 12000,
                'tax_rate' => 16,
                'tax_amount' => 1920,
                'unit_cost_base' => 12000,
            ]);
        }
    }

    private function createRoomsAndKitchen(): void
    {
        foreach ($this->branches as $branchIndex => $branchId) {
            $floorId = $this->id('floors', $this->stamp($this->start->copy()->addDays(350 + $branchIndex)) + [
                'tenant_id' => $this->tenantId,
                'branch_id' => $branchId,
                'name' => 'Ground Floor ' . ($branchIndex + 1),
                'sort_order' => $branchIndex,
                'is_active' => true,
            ]);
            for ($i = 1; $i <= 10; $i++) {
                $this->tables[] = $this->id('dining_tables', $this->stamp($this->start->copy()->addDays(351 + $branchIndex)) + [
                    'tenant_id' => $this->tenantId,
                    'branch_id' => $branchId,
                    'floor_id' => $floorId,
                    'number' => 'B' . ($branchIndex + 1) . '-T' . $i,
                    'seats' => 2 + (($i % 4) * 2),
                    'x' => 5 + (($i % 5) * 18),
                    'y' => 5 + ((int) ($i / 5) * 35),
                    'shape' => $i % 2 ? 'square' : 'round',
                    'status' => 'free',
                    'is_active' => true,
                ]);
            }
            foreach (['Grill', 'Fry', 'Bar'] as $i => $name) {
                $stationId = $this->id('stations', $this->stamp($this->start->copy()->addDays(360 + $branchIndex)) + [
                    'tenant_id' => $this->tenantId,
                    'branch_id' => $branchId,
                    'name' => $name . ' ' . $branchIndex,
                    'code' => strtoupper(substr($name, 0, 2)) . $branchIndex,
                    'color' => ['#ef4444', '#f59e0b', '#3b82f6'][$i],
                    'printer_target' => null,
                    'is_default' => $i === 0,
                    'is_active' => true,
                    'sort_order' => $i,
                ]);
                $this->stations[] = $stationId;
                foreach (array_slice($this->menuItems, $i * 5, 20) as $menuId) {
                    $this->insertRows('station_menu_item', [$this->stamp($this->start->copy()->addDays(361 + $branchIndex)) + [
                        'tenant_id' => $this->tenantId,
                        'station_id' => $stationId,
                        'menu_item_id' => $menuId,
                    ]]);
                }
            }
        }

        foreach (array_slice($this->tables, 0, 60) as $i => $tableId) {
            $date = $this->start->copy()->addDays(400 + ($i * 20));
            $this->id('table_sessions', $this->stamp($date) + [
                'tenant_id' => $this->tenantId,
                'branch_id' => $this->branches[$i % count($this->branches)],
                'dining_table_id' => $tableId,
                'waiter_id' => $this->users[$i % count($this->users)],
                'opened_by' => $this->users[$i % count($this->users)],
                'closed_by' => $this->users[($i + 1) % count($this->users)],
                'covers' => 2 + ($i % 5),
                'status' => 'closed',
                'business_date' => $date->toDateString(),
                'seated_at' => $date->copy()->setTime(19, 0),
                'closed_at' => $date->copy()->setTime(21, 0),
                'merged_into_id' => null,
                'notes' => 'Historical dining session',
            ]);
        }
    }

    private function createStaffAndBooks(): void
    {
        $employees = [];
        for ($i = 0; $i < 20; $i++) {
            $employeeId = $this->id('employees', $this->stamp($this->start->copy()->addDays(390 + $i)) + [
                'tenant_id' => $this->tenantId,
                'branch_id' => $this->branches[$i % count($this->branches)],
                'user_id' => $this->users[$i],
                'code' => 'EMP-FIVE-' . ($i + 1),
                'first_name' => 'Employee',
                'last_name' => (string) ($i + 1),
                'mobile' => '+92-301-9000' . str_pad((string) $i, 3, '0', STR_PAD_LEFT),
                'national_id' => null,
                'position' => ['cashier', 'chef', 'waiter', 'manager', 'kitchen_staff'][$i % 5],
                'employee_type' => 'full_time',
                'joining_date' => $this->start->copy()->addDays(390 + $i)->toDateString(),
                'left_on' => null,
                'is_active' => true,
                'notes' => null,
            ]);
            $employees[] = $employeeId;
            $this->id('salary_structures', $this->stamp($this->start->copy()->addDays(390 + $i)) + [
                'tenant_id' => $this->tenantId,
                'employee_id' => $employeeId,
                'pay_type' => 'monthly',
                'salary_type' => 'fixed',
                'base_amount' => 4500000 + ($i * 150000),
                'effective_from' => $this->start->copy()->addDays(390 + $i)->toDateString(),
                'effective_to' => null,
            ]);
        }
        $shiftIds = [];
        foreach ([['Morning', '09:00:00', '17:00:00'], ['Evening', '17:00:00', '01:00:00'], ['Night', '21:00:00', '05:00:00']] as $i => $shift) {
            $shiftIds[] = $this->id('shifts', $this->stamp($this->start->copy()->addDays(400 + $i)) + [
                'tenant_id' => $this->tenantId,
                'branch_id' => $this->branches[$i],
                'name' => $shift[0],
                'starts_at' => $shift[1],
                'ends_at' => $shift[2],
                'break_minutes' => 45,
                'is_active' => true,
            ]);
        }
        for ($i = 0; $i < 300; $i++) {
            $date = $this->start->copy()->addDays(410 + ($i % 1700));
            $employee = $employees[$i % count($employees)];
            $shift = $shiftIds[$i % count($shiftIds)];
            $this->id('shift_assignments', $this->stamp($date) + [
                'tenant_id' => $this->tenantId,
                'shift_id' => $shift,
                'employee_id' => $employee,
                'business_date' => $date->toDateString(),
                'notes' => null,
            ]);
            $clockIn = $date->copy()->setTime(9 + ($i % 3) * 8, $i % 15);
            $this->id('attendance', $this->stamp($date) + [
                'tenant_id' => $this->tenantId,
                'branch_id' => $this->branches[$i % count($this->branches)],
                'employee_id' => $employee,
                'shift_id' => $shift,
                'business_date' => $date->toDateString(),
                'clock_in' => $clockIn,
                'clock_out' => $clockIn->copy()->addHours(8),
                'status' => $i % 29 === 0 ? 'half_day' : 'present',
                'hours_worked' => $i % 29 === 0 ? 4 : 8,
                'overtime_hours' => $i % 11 === 0 ? 1.5 : 0,
                'late_minutes' => $i % 13,
                'notes' => null,
            ]);
        }

        for ($i = 0; $i < 10; $i++) {
            $date = $this->start->copy()->addMonths($i * 6);
            $employee = $employees[$i % count($employees)];
            $this->id('advances', $this->stamp($date) + [
                'tenant_id' => $this->tenantId,
                'employee_id' => $employee,
                'advanced_on' => $date->toDateString(),
                'amount' => 50000 + ($i * 5000),
                'recovered_amount' => $i % 3 === 0 ? 50000 + ($i * 5000) : 0,
                'status' => $i % 3 === 0 ? 'recovered' : 'outstanding',
                'reason' => 'Historical staff advance',
                'created_by' => $this->users[$i],
            ]);
            $this->id('deductions', $this->stamp($date) + [
                'tenant_id' => $this->tenantId,
                'employee_id' => $employee,
                'type' => 'fine',
                'description' => 'Historical deduction',
                'amount' => 5000 + ($i * 1000),
                'effective_on' => $date->toDateString(),
                'is_recurring' => $i % 2 === 0,
                'is_active' => true,
            ]);
        }

        for ($i = 0; $i < 60; $i++) {
            $periodStart = $this->start->copy()->addMonths($i);
            $periodEnd = $periodStart->copy()->addMonth()->subDay();
            $gross = 0;
            $lineData = [];
            foreach ($employees as $employeeId) {
                $base = 4500000;
                $gross += $base;
                $lineData[] = [$employeeId, $base];
            }
            $runId = $this->id('payroll_runs', $this->stamp($periodStart) + [
                'tenant_id' => $this->tenantId,
                'branch_id' => $this->branches[$i % count($this->branches)],
                'number' => 'PAY-FIVE-' . str_pad((string) ($i + 1), 4, '0', STR_PAD_LEFT),
                'period_start' => $periodStart->toDateString(),
                'period_end' => $periodEnd->toDateString(),
                'status' => 'paid',
                'gross_total' => $gross,
                'deduction_total' => 100000,
                'net_total' => $gross - 100000,
                'posted_at' => $periodEnd->copy()->addDays(2),
                'posted_by' => $this->users[0],
                'created_by' => $this->users[0],
                'notes' => 'Historical payroll run',
            ]);
            foreach ($lineData as $line) {
                $this->id('payroll_lines', $this->stamp($periodStart) + [
                    'tenant_id' => $this->tenantId,
                    'payroll_run_id' => $runId,
                    'employee_id' => $line[0],
                    'employee_name' => 'Historical Employee ' . $line[0],
                    'pay_type' => 'monthly',
                    'days_worked' => 26,
                    'hours_worked' => 208,
                    'overtime_hours' => 2,
                    'base_pay' => $line[1],
                    'allowances' => 750000,
                    'overtime_pay' => 60000,
                    'gross_pay' => $line[1] + 810000,
                    'advance_recovered' => 0,
                    'deductions' => 5000,
                    'net_pay' => $line[1] + 805000,
                    'notes' => null,
                ]);
            }
        }

        $this->call(ChartOfAccountsSeeder::class);
        $this->accounts = DB::table('accounts')->where('tenant_id', $this->tenantId)->pluck('id', 'code')->all();
        $openingDate = $this->start->copy()->addDays(1);
        $openingId = $this->id('opening_balance_entries', $this->stamp($openingDate) + [
            'tenant_id' => $this->tenantId,
            'branch_id' => $this->branches[0],
            'business_date' => $openingDate->toDateString(),
            'status' => 'posted',
            'total_debit' => 50000000,
            'total_credit' => 50000000,
            'reference' => 'OPEN-FIVE-YEAR',
            'created_by' => $this->users[0],
            'posted_by' => $this->users[0],
            'posted_at' => $openingDate->copy()->addHours(2),
        ]);
        $this->insertRows('opening_balance_lines', [
            $this->stamp($openingDate) + ['tenant_id' => $this->tenantId, 'opening_balance_entry_id' => $openingId, 'account_id' => $this->accounts['1110'], 'debit' => 50000000, 'credit' => 0],
            $this->stamp($openingDate) + ['tenant_id' => $this->tenantId, 'opening_balance_entry_id' => $openingId, 'account_id' => $this->accounts['3500'], 'debit' => 0, 'credit' => 50000000],
        ]);
        $expenseCategoryIds = [];
        foreach (['Rent', 'Utilities', 'Payroll', 'Marketing', 'Maintenance'] as $i => $name) {
            $expenseCategoryIds[] = $this->id('expense_categories', $this->stamp($this->start->copy()->addDays(420 + $i)) + [
                'tenant_id' => $this->tenantId,
                'name' => $name,
                'code' => 'EXP-FIVE-' . ($i + 1),
                'bucket' => $i === 0 ? 'rent' : 'operating',
                'account_id' => $this->accounts['6350'] ?? null,
                'is_active' => true,
            ]);
        }
        for ($i = 0; $i < 120; $i++) {
            $date = $this->start->copy()->addDays(430 + (($i * 17) % 1700));
            $this->id('expenses', $this->stamp($date) + [
                'tenant_id' => $this->tenantId,
                'branch_id' => $this->branches[$i % count($this->branches)],
                'expense_category_id' => $expenseCategoryIds[$i % count($expenseCategoryIds)],
                'number' => 'EXP-FIVE-' . str_pad((string) ($i + 1), 5, '0', STR_PAD_LEFT),
                'business_date' => $date->toDateString(),
                'amount' => 25000 + (($i % 10) * 10000),
                'paid_to' => ['Landlord', 'Electric Company', 'Printer Shop', 'Marketing Agency'][$i % 4],
                'payment_method' => $i % 3 ? 'bank' : 'cash',
                'reference' => 'HIST-EXP-' . $i,
                'description' => 'Historical operating expense',
                'cash_movement_id' => null,
                'created_by' => $this->users[$i % count($this->users)],
            ]);
        }
        for ($i = 0; $i < 60; $i++) {
            $date = $this->start->copy()->addDays(450 + (($i * 31) % 1700));
            $amount = 800000 + ($i * 5000);
            $this->insertRows('journal_entries', [
                $this->stamp($date) + [
                    'tenant_id' => $this->tenantId,
                    'branch_id' => $this->branches[$i % count($this->branches)],
                    'account_id' => $this->accounts['6350'] ?? array_values($this->accounts)[0],
                    'business_date' => $date->toDateString(),
                    'reference' => 'JE-FIVE-' . str_pad((string) ($i + 1), 5, '0', STR_PAD_LEFT),
                    'entry_type' => 'general',
                    'reversal_of' => null,
                    'reversed_at' => null,
                    'description' => 'Historical monthly operating posting',
                    'debit' => $amount,
                    'credit' => 0,
                    'source_type' => null,
                    'source_id' => null,
                    'created_by' => $this->users[$i % count($this->users)],
                ],
                $this->stamp($date) + [
                    'tenant_id' => $this->tenantId,
                    'branch_id' => $this->branches[$i % count($this->branches)],
                    'account_id' => $this->accounts['1110'] ?? array_values($this->accounts)[0],
                    'business_date' => $date->toDateString(),
                    'reference' => 'JE-FIVE-' . str_pad((string) ($i + 1), 5, '0', STR_PAD_LEFT),
                    'entry_type' => 'general',
                    'reversal_of' => null,
                    'reversed_at' => null,
                    'description' => 'Historical monthly operating posting',
                    'debit' => 0,
                    'credit' => $amount,
                    'source_type' => null,
                    'source_id' => null,
                    'created_by' => $this->users[$i % count($this->users)],
                ],
            ]);
        }
    }

    private function createHistoricalSales(): void
    {
        foreach (range(0, 240) as $i) {
            $date = $this->start->copy()->addDays($i * 7);
            $this->registerSessions[] = $this->id('register_sessions', $this->stamp($date) + [
                'tenant_id' => $this->tenantId,
                'branch_id' => $this->branches[$i % count($this->branches)],
                'terminal' => 'POS-' . (($i % 4) + 1),
                'cashier_id' => $this->users[$i % count($this->users)],
                'business_date' => $date->toDateString(),
                'status' => 'closed',
                'opening_float' => 100000,
                'expected_cash' => 2500000,
                'counted_cash' => 2500000 + (($i % 5) * 1000),
                'variance' => (($i % 5) * 1000),
                'opened_at' => $date->copy()->setTime(9, 0),
                'closed_at' => $date->copy()->setTime(23, 0),
                'closed_by' => $this->users[($i + 1) % count($this->users)],
                'notes' => null,
            ]);
        }
        foreach ($this->registerSessions as $i => $sessionId) {
            $date = $this->start->copy()->addDays(($i * 7) % 1825);
            $this->id('cash_movements', $this->stamp($date) + [
                'tenant_id' => $this->tenantId,
                'branch_id' => $this->branches[$i % count($this->branches)],
                'register_session_id' => $sessionId,
                'type' => $i % 2 ? 'cash_out' : 'cash_in',
                'direction' => $i % 2 ? 'out' : 'in',
                'amount' => 20000 + ($i * 100),
                'reason_code' => $i % 2 ? 'supplier' : 'opening_float',
                'reason' => 'Historical cash movement',
                'attachment' => null,
                'created_by' => $this->users[$i % count($this->users)],
            ]);
        }

        $orderRows = [];
        $itemRows = [];
        $orderMeta = [];
        $paymentRows = [];
        $invoiceRows = [];
        $printRows = [];
        $kitchenRows = [];
        $deliveryRows = [];
        $loyaltyRows = [];
        $splitRows = [];
        $splitItemRows = [];

        for ($i = 0; $i < 1200; $i++) {
            $date = $this->start->copy()->addDays(($i * 3) % 1825)->setTime(10 + ($i % 12), $i % 60);
            $uuid = (string) Str::uuid();
            $customer = $this->customers[$i % count($this->customers)];
            $branch = $this->branches[$i % count($this->branches)];
            $type = $i % 7 === 0 ? 'delivery' : ($i % 4 === 0 ? 'takeaway' : 'dine_in');
            $variant1 = $this->variants[$i % count($this->variants)];
            $variant2 = $this->variants[($i + 17) % count($this->variants)];
            $price1 = 45000 + (($i % 12) * 5000);
            $price2 = 50000 + (($i % 10) * 5000);
            $qty1 = 1 + ($i % 3);
            $qty2 = 1 + (($i + 1) % 2);
            $subtotal = ($price1 * $qty1) + ($price2 * $qty2);
            $discount = $i % 10 === 0 ? 5000 : 0;
            $tax = (int) round(($subtotal - $discount) * 0.16);
            $total = $subtotal - $discount + $tax;
            $sessionId = $this->registerSessions[$i % count($this->registerSessions)];
            $tableId = $type === 'dine_in' ? $this->tables[$i % count($this->tables)] : null;
            $orderRows[] = [
                'id' => $uuid,
                'tenant_id' => $this->tenantId,
                'branch_id' => $branch,
                'order_number' => 10001 + $i,
                'order_type' => $type,
                'status' => 'completed',
                'table_label' => $tableId ? 'Table ' . $tableId : null,
                'customer_name' => is_array($customer) ? 'Customer ' . $customer['id'] : null,
                'customer_phone' => null,
                'cashier_id' => $this->users[$i % count($this->users)],
                'register_session_id' => $sessionId,
                'dining_table_id' => $tableId,
                'table_session_id' => null,
                'waiter_id' => $this->users[($i + 2) % count($this->users)],
                'customer_id' => is_array($customer) ? $customer['id'] : $customer,
                'customer_address_id' => $type === 'delivery' && is_array($customer) ? $this->customerAddresses[$i % count($this->customerAddresses)] : null,
                'aggregator_id' => null,
                'external_reference' => null,
                'subtotal' => $subtotal,
                'discount_total' => $discount,
                'tax_total' => $tax,
                'rounding_adjustment' => 0,
                'total' => $total,
                'discount_type' => $discount ? 'amount' : null,
                'discount_reason' => $discount ? 'Historical loyalty discount' : null,
                'notes' => null,
                'completed_at' => $date->copy()->addMinutes(35),
                'stock_deducted_at' => $date->copy()->addMinutes(36),
                'voided_at' => null,
                'void_reason' => null,
                'confirmed_at' => $date->copy()->addMinutes(3),
                'created_at' => $date,
                'updated_at' => $date->copy()->addMinutes(36),
            ];
            $itemRows[] = $this->stamp($date) + [
                'tenant_id' => $this->tenantId,
                'order_id' => $uuid,
                'menu_item_id' => $this->menuItems[$i % count($this->menuItems)],
                'variant_id' => $variant1,
                'name' => 'Historical Menu Item A',
                'unit_price' => $price1,
                'tax_rate' => 16,
                'tax_inclusive' => false,
                'unit_cost' => 18000,
                'quantity' => $qty1,
                'line_discount' => 0,
                'line_total' => $price1 * $qty1,
                'is_half_and_half' => false,
                'notes' => null,
                'is_voided' => false,
                'void_reason' => null,
                'voided_at' => null,
            ];
            $itemRows[] = $this->stamp($date) + [
                'tenant_id' => $this->tenantId,
                'order_id' => $uuid,
                'menu_item_id' => $this->menuItems[($i + 1) % count($this->menuItems)],
                'variant_id' => $variant2,
                'name' => 'Historical Menu Item B',
                'unit_price' => $price2,
                'tax_rate' => 16,
                'tax_inclusive' => false,
                'unit_cost' => 21000,
                'quantity' => $qty2,
                'line_discount' => $discount,
                'line_total' => ($price2 * $qty2) - $discount,
                'is_half_and_half' => false,
                'notes' => null,
                'is_voided' => false,
                'void_reason' => null,
                'voided_at' => null,
            ];
            $orderMeta[] = ['uuid' => $uuid, 'date' => $date, 'branch' => $branch, 'total' => $total, 'customer' => $customer, 'type' => $type];
            $paymentRows[] = $this->stamp($date->copy()->addMinutes(37)) + [
                'tenant_id' => $this->tenantId,
                'order_id' => $uuid,
                'payment_method_id' => $this->paymentMethods[$i % count($this->paymentMethods)],
                'amount' => $total,
                'tax_attributed' => $tax,
                'tendered' => $i % 3 === 0 ? $total + 5000 : null,
                'change' => $i % 3 === 0 ? 5000 : null,
                'reference' => $i % 3 === 0 ? null : 'TXN-FIVE-' . $i,
                'created_by' => $this->users[$i % count($this->users)],
            ];
            $invoiceRows[] = $this->stamp($date->copy()->addMinutes(38)) + [
                'tenant_id' => $this->tenantId,
                'order_id' => $uuid,
                'branch_id' => $branch,
                'invoice_number' => 'SALE-FIVE-' . str_pad((string) ($i + 1), 6, '0', STR_PAD_LEFT),
                'subtotal' => $subtotal,
                'discount_total' => $discount,
                'tax_total' => $tax,
                'rounding_adjustment' => 0,
                'total' => $total,
                'fiscal_number' => null,
                'fiscal_qr' => null,
                'issued_at' => $date->copy()->addMinutes(38),
            ];
            if ($i % 3 === 0) {
                $kitchenRows[] = ['date' => $date, 'uuid' => $uuid, 'branch' => $branch, 'orderNumber' => 10001 + $i, 'itemId' => $this->menuItems[$i % count($this->menuItems)]];
            }
            if ($type === 'delivery') {
                $deliveryRows[] = ['date' => $date, 'uuid' => $uuid, 'branch' => $branch, 'customer' => $customer, 'total' => $total];
            }
            if (is_array($customer)) {
                $loyaltyRows[] = $this->stamp($date->copy()->addMinutes(40)) + [
                    'tenant_id' => $this->tenantId,
                    'loyalty_account_id' => $customer['loyalty'],
                    'order_id' => $uuid,
                    'type' => 'earn',
                    'points' => (int) floor($total / 10000),
                    'value' => 0,
                    'expires_at' => $date->copy()->addYear()->toDateString(),
                    'note' => 'Points earned on historical order',
                    'created_by' => $this->users[$i % count($this->users)],
                ];
            }
            if ($i % 20 === 0) {
                $splitRows[] = ['meta' => ['date' => $date, 'uuid' => $uuid, 'total' => $total]];
            }
        }
        $this->insertRows('orders', $orderRows);
        $this->insertRows('order_items', $itemRows);
        $this->insertRows('payments', $paymentRows);
        $this->insertRows('invoices', $invoiceRows);
        $modifierIds = DB::table('modifiers')->where('tenant_id', $this->tenantId)->orderBy('id')->pluck('id')->all();
        $modifierGroupIds = DB::table('modifier_groups')->where('tenant_id', $this->tenantId)->orderBy('id')->pluck('id')->all();
        $insertedItems = DB::table('order_items')->where('tenant_id', $this->tenantId)->orderBy('id')->limit(800)->get();
        foreach ($insertedItems as $i => $item) {
            if ($i % 2 === 0) {
                $this->id('order_item_modifiers', $this->stamp($this->start->copy()->addDays(($i * 3) % 1825)) + [
                    'tenant_id' => $this->tenantId,
                    'order_item_id' => $item->id,
                    'modifier_id' => $modifierIds[$i % count($modifierIds)] ?? null,
                    'modifier_group_id' => $modifierGroupIds[$i % count($modifierGroupIds)] ?? null,
                    'name' => 'Historical Extra',
                    'price_delta' => 10000,
                    'unit_cost' => 2000,
                    'quantity' => 1,
                ]);
            }
            if ($i % 17 === 0) {
                $this->id('order_item_halves', $this->stamp($this->start->copy()->addDays(($i * 3) % 1825)) + [
                    'tenant_id' => $this->tenantId,
                    'order_item_id' => $item->id,
                    'variant_id' => $this->variants[$i % count($this->variants)],
                    'name' => 'Half Historical Special',
                    'multiplier' => 0.5,
                    'price' => 25000,
                    'unit_cost' => 9000,
                    'sort_order' => 0,
                ]);
            }
        }
        foreach (array_slice($orderMeta, 0, 80) as $i => $meta) {
            $customer = is_array($meta['customer']) ? $meta['customer']['id'] : $meta['customer'];
            $paymentId = $this->id('customer_payments', $this->stamp($meta['date']) + [
                'tenant_id' => $this->tenantId,
                'branch_id' => $meta['branch'],
                'customer_id' => $customer,
                'number' => 'CP-FIVE-' . str_pad((string) ($i + 1), 4, '0', STR_PAD_LEFT),
                'received_at' => $meta['date']->toDateString(),
                'amount' => $meta['total'],
                'method' => 'cash',
                'reference' => 'CUSTOMER-SETTLE-' . $i,
                'bank_name' => null,
                'cheque_number' => null,
                'cheque_date' => null,
                'notes' => 'Historical customer payment',
                'created_by' => $this->users[$i % count($this->users)],
            ]);
            $this->id('customer_transactions', $this->stamp($meta['date']) + [
                'tenant_id' => $this->tenantId,
                'branch_id' => $meta['branch'],
                'customer_id' => $customer,
                'order_id' => $meta['uuid'],
                'type' => 'credit',
                'event' => 'payment',
                'amount' => $meta['total'],
                'balance_after' => 0,
                'source_type' => 'CustomerPayment',
                'source_id' => (string) $paymentId,
                'reference' => 'CP-FIVE-' . str_pad((string) ($i + 1), 4, '0', STR_PAD_LEFT),
                'journal_reference' => 'CP-JE-FIVE-' . $i,
                'transaction_date' => $meta['date']->toDateString(),
                'note' => 'Historical customer ledger payment',
                'created_by' => $this->users[$i % count($this->users)],
            ]);
        }
        $this->insertRows('print_jobs', array_map(fn($m) => $this->stamp($m['date']) + [
            'tenant_id' => $this->tenantId,
            'branch_id' => $m['branch'],
            'order_id' => $m['uuid'],
            'invoice_id' => null,
            'type' => 'receipt',
            'printer_target' => null,
            'copies' => 1,
            'open_drawer' => false,
            'payload' => null,
            'status' => 'done',
            'attempts' => 1,
            'max_attempts' => 3,
            'last_error' => null,
            'printed_at' => $m['date']->copy()->addMinutes(39),
        ], $orderMeta));
        $this->insertRows('loyalty_transactions', $loyaltyRows);

        $invoiceIds = DB::table('invoices')->where('tenant_id', $this->tenantId)->pluck('id', 'order_id')->all();
        foreach ($orderMeta as $i => $m) {
            DB::table('customers')->where('id', is_array($m['customer']) ? $m['customer']['id'] : $m['customer'])->update([
                'orders_count' => DB::raw('orders_count + 1'),
                'total_spend' => DB::raw('total_spend + ' . $m['total']),
                'first_order_at' => DB::raw('COALESCE(first_order_at, "' . $m['date']->toDateTimeString() . '")'),
                'last_order_at' => $m['date'],
            ]);
        }

        foreach ($kitchenRows as $i => $m) {
            $ticketId = $this->id('kitchen_tickets', $this->stamp($m['date']->copy()->addMinutes(5)) + [
                'tenant_id' => $this->tenantId,
                'branch_id' => $m['branch'],
                'station_id' => $this->stations[$i % count($this->stations)],
                'order_id' => $m['uuid'],
                'order_number' => $m['orderNumber'],
                'order_type' => 'dine_in',
                'table_label' => null,
                'business_date' => $m['date']->toDateString(),
                'round' => 1,
                'status' => $i % 8 === 0 ? 'preparing' : 'bumped',
                'notes' => null,
                'prep_started_at' => $m['date']->copy()->addMinutes(6),
                'bumped_at' => $m['date']->copy()->addMinutes(25),
                'recalled_at' => null,
                'created_by' => $this->users[$i % count($this->users)],
                'bumped_by' => $this->users[($i + 1) % count($this->users)],
            ]);
            $this->id('kitchen_ticket_items', $this->stamp($m['date']->copy()->addMinutes(5)) + [
                'tenant_id' => $this->tenantId,
                'kitchen_ticket_id' => $ticketId,
                'order_item_id' => null,
                'menu_item_id' => $m['itemId'],
                'name' => 'Historical Kitchen Item',
                'quantity' => 1 + ($i % 3),
                'modifiers' => json_encode([]),
                'halves' => json_encode([]),
                'is_half_and_half' => false,
                'notes' => null,
                'status' => 'bumped',
                'prep_started_at' => $m['date']->copy()->addMinutes(6),
                'bumped_at' => $m['date']->copy()->addMinutes(25),
                'recalled_at' => null,
                'sort_order' => 0,
            ]);
        }

        foreach ($deliveryRows as $i => $m) {
            $customer = is_array($m['customer']) ? $m['customer']['id'] : $m['customer'];
            $this->id('deliveries', $this->stamp($m['date']->copy()->addMinutes(5)) + [
                'tenant_id' => $this->tenantId,
                'branch_id' => $m['branch'],
                'order_id' => $m['uuid'],
                'rider_id' => DB::table('riders')->where('tenant_id', $this->tenantId)->orderBy('id')->offset($i % 10)->value('id'),
                'delivery_zone_id' => DB::table('delivery_zones')->where('tenant_id', $this->tenantId)->orderBy('id')->offset($i % 8)->value('id'),
                'customer_address_id' => $this->customerAddresses[$i % count($this->customerAddresses)],
                'status' => 'delivered',
                'business_date' => $m['date']->toDateString(),
                'assigned_at' => $m['date']->copy()->addMinutes(5),
                'dispatched_at' => $m['date']->copy()->addMinutes(15),
                'delivered_at' => $m['date']->copy()->addMinutes(55),
                'failure_reason' => null,
                'cod_amount' => $m['total'],
                'collected_amount' => $m['total'],
                'settled_at' => $m['date']->copy()->addHours(2),
                'cash_movement_id' => null,
                'notes' => 'Historical delivered order for customer ' . $customer,
            ]);
        }

        foreach ($splitRows as $i => $split) {
            $m = $split['meta'];
            $splitId = $this->id('order_splits', $this->stamp($m['date']) + [
                'tenant_id' => $this->tenantId,
                'order_id' => $m['uuid'],
                'sequence' => 1,
                'method' => 'evenly',
                'label' => 'Historical split bill',
                'amount' => $m['total'],
                'amount_paid' => $m['total'],
                'status' => 'paid',
                'paid_at' => $m['date']->copy()->addMinutes(40),
            ]);
            $splitItem = DB::table('order_items')->where('order_id', $m['uuid'])->orderBy('id')->first();
            if ($splitItem) {
                $this->id('order_split_items', $this->stamp($m['date']) + [
                    'tenant_id' => $this->tenantId,
                    'order_split_id' => $splitId,
                    'order_item_id' => $splitItem->id,
                    'amount' => (int) floor($m['total'] / 2),
                ]);
            }
        }
    }

    private function createStockAdjustments(): void
    {
        for ($i = 0; $i < count($this->inventoryItems); $i++) {
            $date = $this->start->copy()->addDays(500 + $i);
            $stockId = $this->id('stocks', $this->stamp($date) + [
                'tenant_id' => $this->tenantId,
                'branch_id' => $this->branches[$i % count($this->branches)],
                'inventory_item_id' => $this->inventoryItems[$i],
                'batch_number' => 'BATCH-FIVE-' . $i,
                'expiry_date' => $date->copy()->addMonths(6)->toDateString(),
                'quantity_base' => 100 + ($i * 3),
                'unit_cost' => 180 + ($i * 7),
                'selling_price' => null,
                'total_cost' => (100 + ($i * 3)) * (180 + ($i * 7)),
                'received_at' => $date,
                'source_type' => 'HistoricalSeed',
                'source_id' => (string) $i,
            ]);
            $this->id('stock_movements', $this->stamp($date) + [
                'tenant_id' => $this->tenantId,
                'branch_id' => $this->branches[$i % count($this->branches)],
                'inventory_item_id' => $this->inventoryItems[$i],
                'stock_id' => $stockId,
                'type' => 'purchase',
                'quantity_base' => 100 + ($i * 3),
                'unit_cost' => 180 + ($i * 7),
                'value' => (100 + ($i * 3)) * (180 + ($i * 7)),
                'source_type' => 'HistoricalSeed',
                'source_id' => (string) $stockId,
                'reason_code' => 'opening_stock',
                'reason' => 'Historical opening stock',
                'business_date' => $date->toDateString(),
                'created_by' => $this->users[$i % count($this->users)],
                'journal_reference' => 'STK-FIVE-' . $i,
            ]);
        }

        for ($i = 0; $i < 12; $i++) {
            $date = $this->start->copy()->addDays(550 + ($i * 100));
            $wastageId = $this->id('wastages', $this->stamp($date) + [
                'tenant_id' => $this->tenantId,
                'branch_id' => $this->branches[$i % count($this->branches)],
                'number' => 'WST-FIVE-' . str_pad((string) ($i + 1), 4, '0', STR_PAD_LEFT),
                'business_date' => $date->toDateString(),
                'notes' => 'Historical kitchen wastage',
                'total_value' => 25000,
                'created_by' => $this->users[$i % count($this->users)],
            ]);
            $this->id('wastage_lines', $this->stamp($date) + [
                'tenant_id' => $this->tenantId,
                'wastage_id' => $wastageId,
                'inventory_item_id' => $this->inventoryItems[$i],
                'unit_id' => $this->units['kg'],
                'quantity' => 2,
                'quantity_base' => 2,
                'reason_code' => ['spoilage', 'staff_meal', 'expiry'][$i % 3],
                'reason' => 'Historical adjustment',
                'unit_cost' => 5000,
                'value' => 10000,
            ]);
        }

        for ($i = 0; $i < 6; $i++) {
            $date = $this->start->copy()->addDays(600 + ($i * 180));
            $countId = $this->id('stock_counts', $this->stamp($date) + [
                'tenant_id' => $this->tenantId,
                'branch_id' => $this->branches[$i % count($this->branches)],
                'number' => 'COUNT-FIVE-' . ($i + 1),
                'status' => 'posted',
                'business_date' => $date->toDateString(),
                'notes' => 'Historical stock count',
                'posted_at' => $date->copy()->addHours(4),
                'posted_by' => $this->users[$i],
                'created_by' => $this->users[$i],
                'journal_reference' => 'COUNT-JE-FIVE-' . $i,
            ]);
            for ($j = 0; $j < 10; $j++) {
                $this->id('stock_count_lines', $this->stamp($date) + [
                    'tenant_id' => $this->tenantId,
                    'stock_count_id' => $countId,
                    'inventory_item_id' => $this->inventoryItems[($i * 10 + $j) % count($this->inventoryItems)],
                    'theoretical_base' => 100,
                    'counted_base' => 98,
                    'variance_base' => -2,
                    'unit_cost' => 5000,
                    'variance_value' => -10000,
                    'note' => 'Historical count variance',
                ]);
            }
        }
    }

    private function createFiscalAndApprovals(): void
    {
        $branch = $this->branches[0];
        $this->id('fiscal_profiles', $this->stamp($this->start->copy()->addDays(700)) + [
            'tenant_id' => $this->tenantId,
            'branch_id' => $branch,
            'provider' => 'fbr',
            'is_enabled' => false,
            'environment' => 'sandbox',
            'pos_id' => 'POS-FIVE-YEAR',
            'credentials' => null,
            'endpoint' => null,
        ]);
        $aggregatorId = $this->id('aggregators', $this->stamp($this->start->copy()->addDays(701)) + [
            'tenant_id' => $this->tenantId,
            'name' => 'Food Delivery Partner',
            'code' => 'FDP',
            'api_token' => null,
            'is_active' => true,
            'auto_accept' => true,
        ]);
        foreach (array_slice($this->variants, 0, 20) as $i => $variantId) {
            $this->id('aggregator_skus', $this->stamp($this->start->copy()->addDays(701)) + [
                'tenant_id' => $this->tenantId,
                'aggregator_id' => $aggregatorId,
                'external_sku' => 'FDP-' . $i,
                'external_name' => 'Delivery Menu Item ' . $i,
                'menu_item_variant_id' => $variantId,
            ]);
        }

        $invoiceIds = DB::table('invoices')->where('tenant_id', $this->tenantId)->orderBy('id')->pluck('id', 'order_id')->take(40);
        foreach ($invoiceIds as $orderId => $invoiceId) {
            $this->id('fiscal_invoices', $this->stamp($this->start->copy()->addDays(800)) + [
                'tenant_id' => $this->tenantId,
                'branch_id' => $branch,
                'invoice_id' => $invoiceId,
                'order_id' => $orderId,
                'status' => 'skipped',
                'business_date' => $this->start->copy()->addDays(800)->toDateString(),
                'fiscal_number' => null,
                'fiscal_qr' => null,
                'provider' => 'fbr',
                'attempts' => 0,
                'submitted_at' => null,
                'last_error' => 'Historical sandbox record',
                'request_payload' => json_encode(['historical' => true]),
                'response_payload' => null,
            ]);
        }
        $this->id('approvals', $this->stamp($this->start->copy()->addDays(850)) + [
            'tenant_id' => $this->tenantId,
            'branch_id' => $branch,
            'action' => 'discount',
            'requested_by' => $this->users[1],
            'approved_by' => $this->users[0],
            'reason' => 'Historical manager-approved discount',
            'approvable_type' => null,
            'approvable_id' => null,
            'metadata' => json_encode(['amount' => 5000]),
            'approved_at' => $this->start->copy()->addDays(850),
        ]);
    }

    private function stamp(Carbon $date): array
    {
        return ['created_at' => $date, 'updated_at' => $date];
    }

    private function id(string $table, array $row): int
    {
        return (int) DB::table($table)->insertGetId($row);
    }

    private function insertRows(string $table, array $rows): void
    {
        foreach (array_chunk($rows, 500) as $chunk) {
            if ($chunk) {
                DB::table($table)->insert($chunk);
            }
        }
    }

    private function rowCount(): int
    {
        $tables = ['branches', 'users', 'settings', 'subscriptions', 'subscription_invoices', 'tenant_modules', 'units', 'categories', 'taxes', 'inventory_items', 'menu_items', 'menu_item_variants', 'modifier_groups', 'modifiers', 'menu_item_modifier_group', 'recipes', 'recipe_lines', 'price_rules', 'price_rule_conditions', 'combos', 'combo_slots', 'combo_slot_options', 'customers', 'customer_addresses', 'customer_payments', 'customer_transactions', 'delivery_zones', 'loyalty_accounts', 'loyalty_transactions', 'payment_methods', 'riders', 'suppliers', 'purchase_orders', 'purchase_order_lines', 'goods_receipts', 'goods_receipt_lines', 'purchase_returns', 'purchase_return_lines', 'supplier_payments', 'supplier_transactions', 'floors', 'dining_tables', 'table_sessions', 'stations', 'station_menu_item', 'employees', 'salary_structures', 'shifts', 'shift_assignments', 'attendance', 'advances', 'deductions', 'payroll_runs', 'payroll_lines', 'accounts', 'opening_balance_entries', 'opening_balance_lines', 'expense_categories', 'expenses', 'journal_entries', 'register_sessions', 'cash_movements', 'orders', 'order_items', 'order_item_modifiers', 'order_item_halves', 'payments', 'payment_refunds', 'invoices', 'print_jobs', 'kitchen_tickets', 'kitchen_ticket_items', 'deliveries', 'order_splits', 'order_split_items', 'stocks', 'stock_movements', 'wastages', 'wastage_lines', 'stock_counts', 'stock_count_lines', 'fiscal_profiles', 'fiscal_invoices', 'aggregators', 'aggregator_skus', 'approvals'];
        return (int) DB::table('tenants')->where('id', $this->tenantId)->count() + collect($tables)->sum(fn($table) => DB::table($table)->where('tenant_id', $this->tenantId)->count());
    }
}
