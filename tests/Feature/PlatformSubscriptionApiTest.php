<?php

namespace Tests\Feature;

use App\Models\Module;
use App\Models\Plan;
use App\Models\SuperAdmin;
use App\Models\Tenant;
use App\Models\TenantModule;
use App\Services\FeatureService;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The super admin's side of subscriptions over the API: plans carry their
 * own limits and modules, a tenant is always created on a plan, and a paid
 * period is invoiced paid.
 */
class PlatformSubscriptionApiTest extends TestCase
{
    use RefreshDatabase;

    protected SuperAdmin $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = SuperAdmin::create(['name' => 'Root', 'email' => 'root@platform.test', 'password' => 'secret123', 'is_active' => true]);
    }

    protected function planPayload(array $over = []): array
    {
        return $over + [
            'name' => 'Growth',
            'price' => 1000000,
            'price_yearly' => 10000000,
            'has_trial' => true,
            'trial_days' => 10,
            'modules' => ['tables', 'delivery'],
            'limits' => ['max_branches' => 2, 'max_users' => 10, 'max_terminals' => null],
        ];
    }

    public function test_a_plan_states_its_own_limits_and_modules(): void
    {
        $res = $this->actingAs($this->admin, 'super_admin')
            ->postJson('/api/platform/plans', $this->planPayload())
            ->assertStatus(201)
            ->json('data');

        $this->assertSame(['max_branches' => 2, 'max_users' => 10, 'max_terminals' => null], $res['limits']);
        $this->assertEqualsCanonicalizing(['tables', 'delivery'], $res['modules']);
        $this->assertContains('pos', $res['module_slugs'], 'core modules ride along');
        $this->assertSame('Rs 100,000.00', $res['price_yearly_formatted']);
        $this->assertDatabaseHas('plan_module', [
            'plan_id' => $res['id'],
            'module_id' => Module::where('slug', 'tables')->value('id'),
        ]);
        $this->assertDatabaseHas('plan_features', [
            'plan_id' => $res['id'],
            'key' => 'max_branches',
            'value' => '2',
        ]);
    }

    public function test_a_plan_cannot_be_saved_without_its_limits(): void
    {
        $payload = $this->planPayload();
        unset($payload['limits']);

        $this->actingAs($this->admin, 'super_admin')
            ->postJson('/api/platform/plans', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors('limits');
    }

    /**
     * PLT-001: a trial whose end date has passed is locked out, so the platform
     * counts, lists and filters it as expired — not as a live trial.
     */
    public function test_a_lapsed_trial_counts_as_expired_not_trial(): void
    {
        $live = \App\Models\Tenant::create(['name' => 'Live Trial', 'slug' => 'live-trial', 'status' => \App\Models\Tenant::STATUS_TRIAL, 'trial_ends_at' => now()->addDays(5)]);
        $lapsed = \App\Models\Tenant::create(['name' => 'Zingo Clock', 'slug' => 'zingo-clock', 'status' => \App\Models\Tenant::STATUS_TRIAL, 'trial_ends_at' => now()->subDays(11)]);

        $this->assertTrue($lapsed->isExpired(), 'Login already treats it as expired.');

        $this->actingAs($this->admin, 'super_admin')
            ->getJson('/api/platform/metrics')
            ->assertOk()
            ->assertJsonPath('data.tenants.trial', 1)
            ->assertJsonPath('data.tenants.expired', 1);

        $list = $this->actingAs($this->admin, 'super_admin')->getJson('/api/platform/tenants')->assertOk();
        $list->assertJsonPath('meta.counts.trial', 1)->assertJsonPath('meta.counts.expired', 1);
        $this->assertSame('expired', collect($list['data'])->firstWhere('id', $lapsed->id)['status']);
        $this->assertSame('trial', collect($list['data'])->firstWhere('id', $live->id)['status']);

        $this->assertSame([$lapsed->id], collect($this->actingAs($this->admin, 'super_admin')
            ->getJson('/api/platform/tenants?status=expired')->json('data'))->pluck('id')->all());
        $this->assertSame([$live->id], collect($this->actingAs($this->admin, 'super_admin')
            ->getJson('/api/platform/tenants?status=trial')->json('data'))->pluck('id')->all());
    }

    /** PLT-002: a negative limit is refused like a negative price, never coerced. */
    public function test_a_negative_plan_limit_is_refused_not_coerced(): void
    {
        $plan = $this->actingAs($this->admin, 'super_admin')
            ->postJson('/api/platform/plans', $this->planPayload())
            ->assertCreated()
            ->json('data');

        $this->actingAs($this->admin, 'super_admin')
            ->putJson("/api/platform/plans/{$plan['id']}", [
                'limits' => ['max_branches' => -5, 'max_users' => 10, 'max_terminals' => null],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['limits.max_branches' => 'The branches limit must be at least 1. For no limit, switch on Unlimited.']);

        $this->actingAs($this->admin, 'super_admin')
            ->getJson("/api/platform/plans/{$plan['id']}")
            ->assertJsonPath('data.limits.max_branches', 2);
    }

    public function test_running_the_default_plan_seeder_does_not_overwrite_platform_edits(): void
    {
        $plan = Plan::create([
            'name' => 'My Starter',
            'slug' => 'starter',
            'price' => 999900,
            'price_yearly' => 9999000,
            'trial_days' => 3,
            'has_trial' => true,
        ]);
        $plan->features()->create(['key' => 'max_branches', 'type' => 'limit', 'value' => '9']);
        $plan->modules()->sync(Module::whereIn('slug', ['accounting'])->pluck('id'));

        (new PlanSeeder)->run();

        $saved = $plan->fresh(['features', 'modules']);
        $this->assertSame('My Starter', $saved->name);
        $this->assertSame(999900, $saved->price->paisa);
        $this->assertSame('9', $saved->features->firstWhere('key', 'max_branches')->value);
        $this->assertSame(['accounting'], $saved->modules->pluck('slug')->all());
    }

    public function test_a_tenant_is_never_created_without_a_plan(): void
    {
        $this->actingAs($this->admin, 'super_admin')
            ->postJson('/api/platform/tenants', [
                'name' => 'Planless', 'admin_email' => 'a@planless.test', 'admin_password' => 'Secret-123!',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('plan_id');
    }

    public function test_invalid_trial_and_paid_options_create_no_tenant(): void
    {
        $plan = Plan::create([
            'name' => 'Enterprise',
            'slug' => 'enterprise',
            'price' => 1000000,
            'price_yearly' => 10000000,
            'trial_days' => 0,
            'has_trial' => false,
        ]);
        $before = Tenant::withTrashed()->count();

        $this->actingAs($this->admin, 'super_admin')
            ->postJson('/api/platform/tenants', [
                'name' => 'Rejected Tenant',
                'admin_email' => 'a@rejected-tenant.test',
                'admin_password' => 'Secret-123!',
                'plan_id' => $plan->id,
                'with_trial' => true,
                'with_paid' => false,
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'A subscription needs a trial, a paid period, or both.');

        $this->assertSame($before, Tenant::withTrashed()->count());
        $this->assertDatabaseMissing('users', ['email' => 'a@rejected-tenant.test']);
    }

    public function test_creating_a_tenant_on_a_plan_grants_its_modules_and_a_paid_invoice(): void
    {
        $plan = Plan::create(['name' => 'Growth', 'slug' => 'growth', 'price' => 1000000, 'price_yearly' => 10000000, 'trial_days' => 10, 'has_trial' => true]);
        $plan->modules()->sync(Module::whereIn('slug', ['tables', 'delivery'])->pluck('id'));

        $tenant = $this->actingAs($this->admin, 'super_admin')
            ->postJson('/api/platform/tenants', [
                'name' => 'Planned', 'admin_email' => 'a@planned.test', 'admin_password' => 'Secret-123!',
                'plan_id' => $plan->id, 'billing_cycle' => 'yearly', 'with_trial' => true, 'with_paid' => true,
            ])
            ->assertStatus(201)
            ->json('data');

        $this->assertSame('trialing', $tenant['subscription']['status']);
        $this->assertSame('yearly', $tenant['subscription']['billing_cycle']);
        $this->assertTrue($tenant['subscription']['has_paid_period']);
        $this->assertSame(1, $tenant['users_count']);
        $this->assertSame(1, $tenant['branches_count']);
        $this->assertCount(1, $tenant['users']);
        $this->assertCount(1, $tenant['branches']);
        $this->assertCount(1, $tenant['subscriptions']);
        $this->assertNotEmpty($tenant['modules']);
        $this->assertNotNull($tenant['subscription']['price_formatted']);
        $this->assertNotNull($tenant['subscription']['starts_at']);
        $this->assertNotNull($tenant['subscription']['ends_at']);

        $enabled = collect($tenant['modules'])->where('enabled', true)->pluck('slug')->all();
        $this->assertEqualsCanonicalizing(['pos', 'catalogue', 'settings', 'tables', 'delivery'], $enabled);
        $this->assertFalse(collect($tenant['modules'])->firstWhere('slug', 'accounting')['enabled']);

        // The paid year is invoiced, and the invoice is already paid.
        $this->assertCount(1, $tenant['recent_invoices']);
        $this->assertSame('paid', $tenant['recent_invoices'][0]['status']);
        $this->assertNotNull($tenant['recent_invoices'][0]['plan']);
        $this->assertNotNull($tenant['recent_invoices'][0]['issued_at']);
        $this->assertNotNull($tenant['recent_invoices'][0]['paid_at']);
    }


    public function test_assigning_a_new_subscription_is_persisted_with_plan_limits_and_modules(): void
    {
        $oldPlan = Plan::create(['name' => 'Old', 'slug' => 'old', 'price' => 100000, 'price_yearly' => 1000000, 'trial_days' => 0, 'has_trial' => false]);
        $newPlan = Plan::create(['name' => 'New', 'slug' => 'new', 'price' => 200000, 'price_yearly' => 2000000, 'trial_days' => 0, 'has_trial' => false]);
        $newPlan->features()->create(['key' => 'max_branches', 'type' => 'limit', 'value' => '4']);
        $newPlan->features()->create(['key' => 'max_users', 'type' => 'limit', 'value' => '20']);
        $newPlan->features()->create(['key' => 'max_terminals', 'type' => 'limit', 'value' => '6']);
        $newPlan->modules()->sync(Module::whereIn('slug', ['delivery', 'accounting'])->pluck('id'));

        $tenant = $this->actingAs($this->admin, 'super_admin')
            ->postJson('/api/platform/tenants', [
                'name' => 'Assignable', 'admin_email' => 'a@assignable.test', 'admin_password' => 'Secret-123!',
                'plan_id' => $oldPlan->id, 'with_paid' => true,
            ])->assertStatus(201)->json('data');

        $this->actingAs($this->admin, 'super_admin')
            ->postJson("/api/platform/tenants/{$tenant['id']}/subscription", [
                'plan_id' => $newPlan->id,
                'billing_cycle' => 'monthly',
                'with_trial' => false,
                'with_paid' => true,
            ])
            ->assertCreated()
            ->assertJsonPath('data.plan_id', $newPlan->id);

        $saved = $this->actingAs($this->admin, 'super_admin')
            ->getJson("/api/platform/tenants/{$tenant['id']}")
            ->assertOk()
            ->json('data');

        $this->assertSame($newPlan->id, $saved['subscription']['plan_id']);
        $this->assertSame('active', $saved['subscription']['status']);
        $this->assertEqualsCanonicalizing(['pos', 'catalogue', 'settings', 'delivery', 'accounting'], collect($saved['modules'])->where('enabled', true)->pluck('slug')->all());
        $this->assertCount(2, $saved['subscriptions']);
    }

    public function test_editing_a_plans_modules_updates_the_tenants_on_it(): void
    {
        $plan = Plan::create(['name' => 'Growth', 'slug' => 'growth', 'price' => 1000000, 'price_yearly' => 10000000, 'trial_days' => 0, 'has_trial' => false]);
        $plan->modules()->sync(Module::whereIn('slug', ['tables'])->pluck('id'));

        $tenant = $this->actingAs($this->admin, 'super_admin')
            ->postJson('/api/platform/tenants', [
                'name' => 'Follower', 'admin_email' => 'a@follower.test', 'admin_password' => 'Secret-123!',
                'plan_id' => $plan->id,
            ])->assertStatus(201)->json('data');
        $enabled = fn ($t) => collect($t['modules'])->where('enabled', true)->pluck('slug')->all();
        $this->assertEqualsCanonicalizing(['pos', 'catalogue', 'settings', 'tables'], $enabled($tenant));

        // Accounting joins the plan, tables leaves it.
        $this->actingAs($this->admin, 'super_admin')
            ->putJson("/api/platform/plans/{$plan->id}", [
                'modules' => ['accounting'],
                'limits' => ['max_branches' => 1, 'max_users' => 5, 'max_terminals' => 2],
            ])
            ->assertOk()
            ->assertJsonPath('meta.tenants_resynced', 1);

        $detail = $this->actingAs($this->admin, 'super_admin')->getJson("/api/platform/tenants/{$tenant['id']}")->json('data');
        $this->assertEqualsCanonicalizing(['pos', 'catalogue', 'settings', 'accounting'], $enabled($detail));

        $savedPlan = $this->actingAs($this->admin, 'super_admin')
            ->getJson("/api/platform/plans/{$plan->id}")
            ->assertOk()
            ->json('data');
        $this->assertEqualsCanonicalizing(['accounting'], $savedPlan['modules']);
        $this->assertSame(['max_branches' => 1, 'max_users' => 5, 'max_terminals' => 2], $savedPlan['limits']);

        TenantModule::where('tenant_id', $tenant['id'])->delete();
        app(FeatureService::class)->flush((int) $tenant['id']);

        // The tenant's own session says the same — the cache was dropped.
        $user = \App\Models\User::withoutGlobalScopes()->where('tenant_id', $tenant['id'])->firstOrFail();
        $me = $this->actingAs($user, 'user')->getJson('/api/v1/me')->assertOk()->json();
        $this->assertContains('accounting', $me['tenant']['modules']);
        $this->assertNotContains('tables', $me['tenant']['modules']);
    }

    public function test_renewing_and_ending_from_the_api(): void
    {
        $plan = Plan::create(['name' => 'Growth', 'slug' => 'growth', 'price' => 1000000, 'price_yearly' => 10000000, 'trial_days' => 0, 'has_trial' => false]);

        $tenant = $this->actingAs($this->admin, 'super_admin')
            ->postJson('/api/platform/tenants', [
                'name' => 'Renewer', 'admin_email' => 'a@renewer.test', 'admin_password' => 'Secret-123!',
                'plan_id' => $plan->id, 'billing_cycle' => 'monthly',
            ])->assertStatus(201)->json('data');

        $renewed = $this->actingAs($this->admin, 'super_admin')
            ->postJson("/api/platform/tenants/{$tenant['id']}/subscription/renew", ['billing_cycle' => 'yearly'])
            ->assertStatus(201)->json('data');
        $this->assertSame('yearly', $renewed['billing_cycle']);
        $this->assertSame('active', $renewed['status']);

        $detail = $this->actingAs($this->admin, 'super_admin')->getJson("/api/platform/tenants/{$tenant['id']}")->json('data');
        $this->assertCount(2, $detail['subscriptions']);
        $this->assertSame('cancelled', $detail['subscriptions'][1]['status']);

        $ended = $this->actingAs($this->admin, 'super_admin')
            ->postJson("/api/platform/tenants/{$tenant['id']}/subscription/end", ['reason' => 'Test'])
            ->assertOk()->json('data');
        $this->assertSame('expired', $ended['status']);

        $detail = $this->actingAs($this->admin, 'super_admin')->getJson("/api/platform/tenants/{$tenant['id']}")->json('data');
        $this->assertFalse($detail['access']['allowed']);
        $this->assertSame('expired', $detail['access']['reason']);
    }
}
