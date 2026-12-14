<?php

namespace Tests\Feature;

use App\Models\Module;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\FeatureService;
use App\Services\ModuleService;
use App\Services\SubscriptionService;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * A tenant's subscription over its life: granted with a trial, a paid period
 * or both; moved along by the nightly job; renewed, extended and ended; and
 * what the tenant may open at each point.
 */
class SubscriptionLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $user;

    protected Plan $starter;

    protected Plan $pro;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Sub Test Restaurant',
            'slug' => 'sub-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@sub.test',
            'admin_password' => 'password',
        ]);
        app(TenantContext::class)->set($this->tenant->id);
        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();

        $this->starter = Plan::create(['name' => 'Starter', 'slug' => 'starter', 'price' => 500000, 'price_yearly' => 5000000, 'trial_days' => 14, 'has_trial' => true]);
        $this->starter->modules()->sync(Module::whereIn('slug', ['tables', 'kitchen'])->pluck('id'));

        $this->pro = Plan::create(['name' => 'Pro', 'slug' => 'pro', 'price' => 1500000, 'price_yearly' => 15000000, 'trial_days' => 7, 'has_trial' => true]);
        $this->pro->modules()->sync(Module::where('is_core', false)->pluck('id'));
    }

    protected function service(): SubscriptionService
    {
        return app(SubscriptionService::class);
    }

    protected function modules(): array
    {
        app(FeatureService::class)->flush($this->tenant->id);

        return app(ModuleService::class)->enabledSlugs($this->tenant->fresh());
    }

    /* ---- Granting --------------------------------------------------------- */

    public function test_a_trial_only_subscription_ends_when_the_trial_does(): void
    {
        $sub = $this->service()->assignPlan($this->tenant, $this->starter, ['with_trial' => true, 'with_paid' => false]);

        $this->assertSame(Subscription::STATUS_TRIALING, $sub->status);
        $this->assertTrue($sub->isTrialOnly());
        $this->assertSame(0, $sub->price->paisa);
        $this->assertSame(14, $sub->trialDaysRemaining());
        $this->assertTrue($sub->endsAt()->equalTo($sub->trial_ends_at));
        $this->assertSame(Tenant::STATUS_TRIAL, $this->tenant->fresh()->status);
        $this->assertCount(0, $this->tenant->invoices);
    }

    public function test_a_paid_subscription_runs_one_cycle_and_is_invoiced(): void
    {
        $sub = $this->service()->assignPlan($this->tenant, $this->starter, ['billing_cycle' => 'yearly', 'with_trial' => false, 'with_paid' => true]);

        $this->assertSame(Subscription::STATUS_ACTIVE, $sub->status);
        $this->assertNull($sub->trial_ends_at);
        $this->assertSame(5000000, $sub->price->paisa);
        $this->assertSame(365, (int) round(now()->floatDiffInDays($sub->endsAt())));
        $this->assertSame(Tenant::STATUS_ACTIVE, $this->tenant->fresh()->status);

        $invoice = $this->tenant->invoices()->firstOrFail();
        $this->assertSame(5000000, $invoice->amount->paisa);
        $this->assertSame('paid', $invoice->status);
        $this->assertNotNull($invoice->paid_at);
    }

    public function test_trial_and_paid_run_back_to_back(): void
    {
        $sub = $this->service()->assignPlan($this->tenant, $this->starter, ['with_trial' => true, 'with_paid' => true]);

        $this->assertSame(Subscription::STATUS_TRIALING, $sub->status);
        $this->assertTrue($sub->hasPaidPeriod());
        // 14 days of trial, then a month.
        $this->assertTrue($sub->current_period_end->equalTo($sub->trial_ends_at->copy()->addMonthNoOverflow()));
        $this->assertSame(500000, $sub->price->paisa);
    }

    public function test_a_new_subscription_retires_the_old_one_and_syncs_modules(): void
    {
        $first = $this->service()->assignPlan($this->tenant, $this->starter, ['with_trial' => true, 'with_paid' => false]);
        $this->assertEqualsCanonicalizing(['pos', 'catalogue', 'settings', 'tables', 'kitchen'], $this->modules());

        $second = $this->service()->assignPlan($this->tenant, $this->pro, ['with_paid' => true]);

        $this->assertSame(Subscription::STATUS_CANCELLED, $first->fresh()->status);
        $this->assertSame($second->id, $this->tenant->currentSubscription()->id);
        $this->assertContains('accounting', $this->modules());
        $this->assertCount(2, $this->tenant->subscriptions);
    }

    public function test_a_tenant_never_sold_a_plan_has_every_module(): void
    {
        // Provisioning alone (no plan yet) leaves nothing switched off.
        $this->assertContains('accounting', $this->modules());
        $this->assertContains('delivery', $this->modules());
    }

    public function test_the_plan_limit_on_branches_is_enforced(): void
    {
        $this->starter->modules()->sync(Module::whereIn('slug', ['tables', 'kitchen', 'multi_branch'])->pluck('id'));
        $this->starter->features()->create(['key' => 'max_branches', 'type' => 'limit', 'value' => '1']);
        $this->service()->assignPlan($this->tenant, $this->starter, ['with_paid' => true]);

        // The provisioned main branch already fills the one slot.
        $this->actingAs($this->user, 'user')
            ->postJson('/api/v1/settings/branches', ['name' => 'Second', 'code' => 'SEC'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('max_branches');
    }

    public function test_a_plan_with_no_limit_set_is_unlimited(): void
    {
        $this->starter->modules()->sync(Module::whereIn('slug', ['tables', 'kitchen', 'multi_branch'])->pluck('id'));
        $this->service()->assignPlan($this->tenant, $this->starter, ['with_paid' => true]);

        $this->assertNull(app(FeatureService::class)->limit($this->tenant, 'max_branches'));
        $this->actingAs($this->user, 'user')
            ->postJson('/api/v1/settings/branches', ['name' => 'Second', 'code' => 'SEC'])
            ->assertStatus(201);
    }

    public function test_branch_management_requires_the_multi_branch_module(): void
    {
        $this->service()->assignPlan($this->tenant, $this->starter, ['with_paid' => true]);

        $this->actingAs($this->user, 'user')
            ->getJson('/api/v1/settings/branches')
            ->assertForbidden()
            ->assertJsonPath('error', 'module_disabled')
            ->assertJsonPath('module', 'multi_branch');
    }

    /* ---- Moving along ----------------------------------------------------- */

    public function test_an_ended_trial_with_a_paid_period_becomes_active(): void
    {
        $sub = $this->service()->assignPlan($this->tenant, $this->starter, ['with_trial' => true, 'with_paid' => true]);

        $this->assertNull($this->service()->advance($sub, now()->addDays(13)));
        $this->assertSame(Subscription::STATUS_ACTIVE, $this->service()->advance($sub, now()->addDays(15)));
        $this->assertSame(Tenant::STATUS_ACTIVE, $this->tenant->fresh()->status);
    }

    public function test_an_ended_trial_only_subscription_expires_after_grace(): void
    {
        config(['billing.grace_days' => 3]);
        $sub = $this->service()->assignPlan($this->tenant, $this->starter, ['with_trial' => true, 'with_paid' => false]);

        $this->assertSame(Subscription::STATUS_GRACE, $this->service()->advance($sub, now()->addDays(15)));
        $this->assertSame(Tenant::STATUS_ACTIVE, $this->tenant->fresh()->status, 'grace still grants access');

        $this->assertSame(Subscription::STATUS_EXPIRED, $this->service()->advance($sub->fresh(), now()->addDays(19)));
        $tenant = $this->tenant->fresh();
        $this->assertSame(Tenant::STATUS_EXPIRED, $tenant->status);
        $this->assertSame('expired', $tenant->blockedReason());
    }

    public function test_an_ended_paid_period_expires_straight_away_with_no_grace(): void
    {
        config(['billing.grace_days' => 0]);
        $sub = $this->service()->assignPlan($this->tenant, $this->starter, ['with_paid' => true]);

        $this->assertSame(Subscription::STATUS_EXPIRED, $this->service()->advance($sub, now()->addMonths(2)));
        $this->assertSame(Tenant::STATUS_EXPIRED, $this->tenant->fresh()->status);
    }

    public function test_the_nightly_command_moves_every_subscription(): void
    {
        $sub = $this->service()->assignPlan($this->tenant, $this->starter, ['with_paid' => true]);
        $sub->update(['current_period_end' => now()->subDay()]);

        $this->artisan('billing:process')->assertSuccessful();

        $this->assertSame(Subscription::STATUS_GRACE, $sub->fresh()->status);
    }

    /* ---- Renewing, extending, ending -------------------------------------- */

    public function test_renewing_early_starts_where_the_current_period_ends(): void
    {
        $sub = $this->service()->assignPlan($this->tenant, $this->starter, ['with_paid' => true]);
        $end = $sub->current_period_end;

        $renewed = $this->service()->renew($this->tenant);

        $this->assertSame(Subscription::STATUS_CANCELLED, $sub->fresh()->status);
        $this->assertSame('Renewed', $sub->fresh()->cancellation_reason);
        $this->assertTrue($renewed->current_period_start->equalTo($end));
        $this->assertTrue($renewed->current_period_end->equalTo($end->copy()->addMonthNoOverflow()));
        $this->assertSame(Subscription::STATUS_ACTIVE, $renewed->status);
        $this->assertCount(2, $this->tenant->invoices);
    }

    public function test_renewing_an_expired_subscription_starts_today(): void
    {
        config(['billing.grace_days' => 0]);
        $sub = $this->service()->assignPlan($this->tenant, $this->starter, ['with_paid' => true]);
        $this->service()->advance($sub, now()->addMonths(2));
        $this->assertSame(Tenant::STATUS_EXPIRED, $this->tenant->fresh()->status);

        $renewed = $this->service()->renew($this->tenant->fresh(), 'yearly');

        $this->assertTrue($renewed->current_period_start->isSameDay(now()));
        $this->assertSame('yearly', $renewed->billing_cycle);
        $this->assertSame(5000000, $renewed->price->paisa);
        $this->assertSame(Tenant::STATUS_ACTIVE, $this->tenant->fresh()->status);
    }

    public function test_a_trial_can_be_extended(): void
    {
        $sub = $this->service()->assignPlan($this->tenant, $this->starter, ['with_trial' => true, 'with_paid' => false]);
        $before = $sub->trial_ends_at;

        $extended = $this->service()->extendTrial($this->tenant, 10);

        $this->assertTrue($extended->trial_ends_at->equalTo($before->copy()->addDays(10)));
        $this->assertTrue($extended->endsAt()->equalTo($extended->trial_ends_at));
        $this->assertSame(Subscription::STATUS_TRIALING, $extended->status);
    }

    public function test_an_expired_trial_extended_runs_from_today(): void
    {
        config(['billing.grace_days' => 0]);
        $sub = $this->service()->assignPlan($this->tenant, $this->starter, ['with_trial' => true, 'with_paid' => false]);
        $this->service()->advance($sub, now()->addDays(20));

        Carbon::setTestNow(now()->addDays(20));
        $extended = $this->service()->extendTrial($this->tenant->fresh(), 5);

        $this->assertTrue($extended->trial_ends_at->isSameDay(now()->addDays(5)));
        $this->assertSame(Tenant::STATUS_TRIAL, $this->tenant->fresh()->status);
        Carbon::setTestNow();
    }

    public function test_ending_a_subscription_locks_the_tenant_out(): void
    {
        $this->service()->assignPlan($this->tenant, $this->starter, ['with_paid' => true]);

        $ended = $this->service()->cancel($this->tenant, 'Unpaid');

        $this->assertSame(Subscription::STATUS_EXPIRED, $ended->status);
        $this->assertSame(Tenant::STATUS_EXPIRED, $this->tenant->fresh()->status);
    }

    /* ---- What the tenant may open ------------------------------------------ */

    public function test_a_locked_out_tenant_can_still_ask_who_it_is_but_nothing_else(): void
    {
        config(['billing.grace_days' => 0]);
        $sub = $this->service()->assignPlan($this->tenant, $this->starter, ['with_paid' => true]);
        $this->service()->advance($sub, now()->addMonths(2));

        $me = $this->actingAs($this->user, 'user')->getJson('/api/v1/me')->assertOk()->json();
        $this->assertFalse($me['tenant']['access']['allowed']);
        $this->assertSame('expired', $me['tenant']['access']['reason']);

        $this->actingAs($this->user, 'user')->getJson('/api/v1/billing')->assertOk();

        $this->actingAs($this->user, 'user')->getJson('/api/v1/dashboard')
            ->assertStatus(403)
            ->assertJsonPath('error', 'tenant_blocked')
            ->assertJsonPath('reason', 'expired');
    }

    public function test_a_module_off_the_plan_is_refused_by_the_api(): void
    {
        $this->service()->assignPlan($this->tenant, $this->starter, ['with_paid' => true]);

        $this->actingAs($this->user, 'user')->getJson('/api/v1/accounting/accounts')
            ->assertStatus(403)
            ->assertJsonPath('error', 'module_disabled')
            ->assertJsonPath('module', 'accounting');

        $this->actingAs($this->user, 'user')->getJson('/api/v1/tables/floors')->assertOk();
    }

    public function test_the_session_lists_the_tenants_modules(): void
    {
        $this->service()->assignPlan($this->tenant, $this->starter, ['with_trial' => true, 'with_paid' => false]);

        $me = $this->actingAs($this->user, 'user')->getJson('/api/v1/me')->assertOk()->json();

        $this->assertEqualsCanonicalizing(['pos', 'catalogue', 'settings', 'tables', 'kitchen'], $me['tenant']['modules']);
        $this->assertTrue($me['tenant']['access']['on_trial']);
        $this->assertSame(14, $me['tenant']['subscription']['trial_days_remaining']);
    }
}
