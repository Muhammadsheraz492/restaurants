<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Branch;
use App\Models\DiningTable;
use App\Models\ExpenseCategory;
use App\Models\Floor;
use App\Models\PaymentMethod;
use App\Models\Station;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use App\Support\Roles;
use App\Support\TenantContext;
use Database\Seeders\ChartOfAccountsSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Stands up a brand-new tenant: the tenant record, its first branch, default
 * settings, its own copy of the six built-in roles, and the first admin user.
 * Everything runs in a single transaction so a half-provisioned tenant never
 * exists.
 */
class TenantProvisioningService
{
    public function __construct(
        protected PermissionService $permissions,
        protected TenantContext $context,
    ) {
    }

    /**
     * @param  array{
     *   name:string, slug?:string, trial_days?:int,
     *   branch_name?:string, branch_code?:string,
     *   admin_name:string, admin_email:string, admin_password:string
     * }  $data
     */
    public function provision(array $data): Tenant
    {
        return DB::transaction(function () use ($data) {
            $tenant = Tenant::create([
                'name' => $data['name'],
                'slug' => $data['slug'] ?? $this->uniqueSlug($data['name']),
                'status' => Tenant::STATUS_TRIAL,
                'trial_ends_at' => Carbon::now()->addDays($data['trial_days'] ?? 14),
            ]);

            // Everything below belongs to the new tenant. Rows are stamped with
            // the tenant in context (SEC-011), so switch to it even when this
            // runs while another tenant is signed in.
            return $this->context->runAs($tenant->id, fn () => $this->seedTenant($tenant, $data));
        });
    }

    protected function seedTenant(Tenant $tenant, array $data): Tenant
    {
        $branch = Branch::create([
            'tenant_id' => $tenant->id,
            'name' => $data['branch_name'] ?? 'Main Branch',
            'code' => $data['branch_code'] ?? 'MAIN',
            'is_main' => true,
            'is_active' => true,
        ]);

        // Roles are tenant-owned, so this seeds THIS tenant's copies of the
        // six built-ins together with their starting permission grants.
        $this->permissions->seedRolesForTenant($tenant->id);

        $this->seedSettings($tenant, $branch);
        // NOTE: units/unit_conversions are seeded in Phase 2 once those
        // tables exist (see seedUnits()).
        $this->seedUnits($tenant);
        $this->seedPaymentMethods($tenant);
        $this->seedStations($tenant, $branch);
        // $this->seedFloorPlan($tenant, $branch);
        // The books. Every purchase, payment and payroll posting resolves
        // its accounts out of this, so it has to exist before the tenant
        // can trade — not on first use.
        $this->seedChartOfAccounts($tenant);
        $this->seedExpenseCategories($tenant, $branch);

        $admin = User::create([
            'tenant_id' => $tenant->id,
            'branch_id' => $branch->id,
            'current_branch_id' => $branch->id,
            'name' => $data['admin_name'],
            'email' => $data['admin_email'],
            'password' => $data['admin_password'],
            'is_active' => true,
            'is_owner' => true,
        ]);
        $admin->syncBranchMemberships([$branch->id], $branch->id);

        // Role lookup is scoped to the current tenant, so the assignment has
        // to happen inside this tenant's context.
        $this->context->runAs($tenant->id, fn () => $admin->assignRole(Roles::ADMIN));

        // Every module until a plan says otherwise: the platform always
        // assigns a plan straight after, which rewrites this list.
        app(ModuleService::class)->grantAll($tenant);

        return $tenant->fresh();
    }

    /**
     * The default restaurant chart of accounts. Runs inside the tenant's own
     * context because Account is tenant-scoped, and the seeder looks up by code
     * to stay idempotent.
     */
    protected function seedChartOfAccounts(Tenant $tenant): void
    {
        $this->context->runAs(
            $tenant->id,
            fn () => (new ChartOfAccountsSeeder)->seedTenant($tenant->id),
        );
    }

    /**
     * Starter expense categories, each already pointed at the account an
     * expense of that kind should be debited to, so the first expense a tenant
     * records posts to the right line without any setup.
     */
    protected function seedExpenseCategories(Tenant $tenant, Branch $branch): void
    {
        // name => [bucket, account code]
        $categories = [
            'Rent' => ['rent', '6200'],
            'Electricity & Gas' => ['utilities', '6210'],
            'Water' => ['utilities', '6215'],
            'Telephone & Internet' => ['utilities', '6220'],
            'Kitchen supplies' => ['operating', '6300'],
            'Cleaning & sanitation' => ['operating', '6310'],
            'Repairs & maintenance' => ['operating', '6600'],
            'Transport & fuel' => ['operating', '6700'],
            'Marketing' => ['operating', '6800'],
            'Licences & fees' => ['operating', '6950'],
            'Bank charges' => ['other', '7100'],
            'Miscellaneous' => ['other', '7500'],
        ];

        $this->context->runAs($tenant->id, function () use ($tenant, $branch, $categories) {
            $accounts = Account::query()->pluck('id', 'code');

            foreach ($categories as $name => [$bucket, $code]) {
                ExpenseCategory::create([
                    'tenant_id' => $tenant->id,
                    'branch_id' => $branch->id,
                    'name' => $name,
                    'bucket' => $bucket,
                    'account_id' => $accounts[$code] ?? null,
                    'is_active' => true,
                ]);
            }
        });
    }

    protected function seedSettings(Tenant $tenant, Branch $branch): void
    {
        $defaults = [
            ['key' => 'currency', 'value' => ['value' => 'PKR']],
            ['key' => BusinessDayService::TIMEZONE_SETTING_KEY, 'value' => ['value' => BusinessDayService::defaultTimezone()]],
            ['key' => BusinessDayService::SETTING_KEY, 'value' => ['value' => BusinessDayService::DEFAULT_DAY_START]],
            ['key' => 'tax_inclusive_pricing', 'value' => ['value' => false]],
            ['key' => 'receipt_footer', 'value' => ['value' => 'Thank you for dining with us!']],
        ];

        foreach ($defaults as $setting) {
            $tenant->settings()->create([
                'branch_id' => null, // tenant-wide default
                'key' => $setting['key'],
                'value' => $setting['value'],
            ]);
        }
    }

    /**
     * Seed default units of measure and their conversions to base units
     * (g / ml / piece). Idempotent per tenant.
     */
    protected function seedUnits(Tenant $tenant): void
    {
        // The BASE unit of each dimension — the smallest thing it is counted
        // in. Everything else is built from one of these.
        // code => [name, dimension]
        $bases = [
            'g' => ['Gram', Unit::DIMENSION_WEIGHT],
            'ml' => ['Millilitre', Unit::DIMENSION_VOLUME],
            'pc' => ['Piece', Unit::DIMENSION_COUNT],
        ];

        $created = [];
        foreach ($bases as $code => [$name, $dimension]) {
            $created[$code] = Unit::firstOrCreate(
                ['tenant_id' => $tenant->id, 'code' => $code],
                [
                    'name' => $name,
                    'dimension' => $dimension,
                    'is_base' => true,
                    'base_unit_id' => null,
                    'conversion_factor' => 1,
                    'is_active' => true,
                ],
            );
        }

        // code => [name, base code, how many of the base one of these is]
        $derived = [
            'kg' => ['Kilogram', 'g', 1000],
            'bag' => ['Bag', 'g', 20000],
            'l' => ['Litre', 'ml', 1000],
            'dozen' => ['Dozen', 'pc', 12],
            'crate' => ['Crate', 'pc', 24],
        ];

        foreach ($derived as $code => [$name, $baseCode, $factor]) {
            $base = $created[$baseCode];

            Unit::firstOrCreate(
                ['tenant_id' => $tenant->id, 'code' => $code],
                [
                    'name' => $name,
                    // A unit measures whatever its base measures.
                    'dimension' => $base->dimension,
                    'is_base' => false,
                    'base_unit_id' => $base->id,
                    'conversion_factor' => $factor,
                    'is_active' => true,
                ],
            );
        }
    }

    /** Seed the tender types a new tenant can accept. Idempotent per tenant. */
    protected function seedPaymentMethods(Tenant $tenant): void
    {
        // code => [name, opens_drawer, sort_order]
        $methods = [
            'cash' => ['Cash', true, 0],
            'card' => ['Card', false, 1],
            'wallet' => ['Wallet', false, 2],
            'account' => ['On account', false, 3],
            // Collected by a rider at the door; never opens the drawer.
            'cod' => ['Cash on delivery', false, 4],
        ];

        foreach ($methods as $code => [$name, $opensDrawer, $sort]) {
            PaymentMethod::firstOrCreate(
                ['tenant_id' => $tenant->id, 'code' => $code],
                ['name' => $name, 'opens_drawer' => $opensDrawer, 'is_active' => true, 'sort_order' => $sort],
            );
        }
    }

    /**
     * A starter floor plan so the plan screen is not an empty canvas: one floor
     * with six tables laid out in two rows. Positions are percentages, so the
     * layout looks the same on any screen and can be dragged from there.
     */
    protected function seedFloorPlan(Tenant $tenant, Branch $branch): void
    {
        $floor = Floor::firstOrCreate(
            ['tenant_id' => $tenant->id, 'name' => 'Main floor'],
            ['branch_id' => $branch->id, 'sort_order' => 0, 'is_active' => true],
        );

        // number => [seats, x%, y%, shape]
        $tables = [
            'T1' => [2, 15, 20, 'square'],
            'T2' => [4, 40, 20, 'square'],
            'T3' => [4, 65, 20, 'square'],
            'T4' => [6, 15, 60, 'round'],
            'T5' => [4, 40, 60, 'square'],
            'T6' => [2, 65, 60, 'round'],
        ];

        foreach ($tables as $number => [$seats, $x, $y, $shape]) {
            DiningTable::firstOrCreate(
                ['tenant_id' => $tenant->id, 'floor_id' => $floor->id, 'number' => $number],
                [
                    'branch_id' => $branch->id,
                    'seats' => $seats,
                    'x' => $x,
                    'y' => $y,
                    'shape' => $shape,
                    'status' => DiningTable::STATUS_FREE,
                    'is_active' => true,
                ],
            );
        }
    }

    /**
     * Seed the kitchen prep stations a new tenant starts with. Kitchen is the
     * default station, so any menu item not explicitly routed elsewhere still
     * fires a ticket there. Idempotent per tenant.
     */
    protected function seedStations(Tenant $tenant, Branch $branch): void
    {
        // code => [name, color, is_default, sort_order]
        $stations = [
            'kitchen' => ['Kitchen', '#5B4FCF', true, 0],
            'bar' => ['Bar', '#F2542D', false, 1],
        ];

        foreach ($stations as $code => [$name, $color, $isDefault, $sort]) {
            Station::firstOrCreate(
                ['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'code' => $code],
                ['name' => $name, 'color' => $color, 'is_default' => $isDefault, 'is_active' => true, 'sort_order' => $sort],
            );
        }
    }

    protected function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'tenant';
        $slug = $base;
        $i = 1;

        while (Tenant::where('slug', $slug)->exists()) {
            $slug = $base.'-'.(++$i);
        }

        return $slug;
    }
}
