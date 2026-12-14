<?php

namespace Tests\Feature;

use App\Jobs\SendPasswordResetLink;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantProvisioningService;
use App\Support\OutboundUrl;
use App\Support\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * SEC-006 (CORS), SEC-007 (reset timing), SEC-009 (fiscal SSRF) and
 * SEC-011 (tenant_id / branch_id guarded on every model).
 */
class SecurityLowFindingsTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected Tenant $other;
    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $provision = app(TenantProvisioningService::class);
        $this->other = $provision->provision([
            'name' => 'Other Restaurant', 'slug' => 'other-low', 'admin_name' => 'Other',
            'admin_email' => 'admin@other-low.test', 'admin_password' => 'password',
        ]);
        $this->tenant = $provision->provision([
            'name' => 'Low Restaurant', 'slug' => 'low-test', 'admin_name' => 'Admin',
            'admin_email' => 'admin@low.test', 'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);
        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
    }

    public function test_cors_only_allows_the_app_origin(): void
    {
        config(['cors.allowed_origins' => ['https://app.example.test']]);

        $evil = $this->withHeaders(['Origin' => 'https://evil.example.com', 'Access-Control-Request-Method' => 'GET'])
            ->options('/api/v1/me');
        $this->assertNotSame('*', $evil->headers->get('Access-Control-Allow-Origin'));
        $this->assertNotSame('https://evil.example.com', $evil->headers->get('Access-Control-Allow-Origin'));

        $this->withHeaders(['Origin' => 'https://app.example.test', 'Access-Control-Request-Method' => 'GET'])
            ->options('/api/v1/me')
            ->assertHeader('Access-Control-Allow-Origin', 'https://app.example.test');
    }

    public function test_forgot_password_does_the_same_work_for_known_and_unknown_emails(): void
    {
        Queue::fake();

        foreach (['admin@low.test', 'nobody@nowhere.test'] as $email) {
            $this->postJson('/api/forgot-password', ['email' => $email])
                ->assertOk()
                ->assertJson(['message' => 'If an account exists for that email, a reset link is on its way.']);
        }

        // Nothing is looked up during the request: both just queue the job.
        Queue::assertPushed(SendPasswordResetLink::class, 2);
        Queue::assertPushed(SendPasswordResetLink::class, fn ($job) => $job->email === 'nobody@nowhere.test');
    }

    public function test_fiscal_endpoint_must_be_an_allowed_public_host(): void
    {
        $save = fn (string $endpoint) => $this->actingAs($this->user, 'user')->putJson('/api/v1/fiscal/profile', [
            'provider' => 'fbr', 'environment' => 'sandbox', 'is_enabled' => false, 'endpoint' => $endpoint,
        ]);

        foreach (['https://127.0.0.1/x', 'https://169.254.169.254/latest', 'https://localhost/', 'https://evil.com/',
            'https://fbr.gov.pk.evil.com/', 'https://user:pw@gw.fbr.gov.pk/'] as $bad) {
            $save($bad)->assertStatus(422)->assertJsonValidationErrors('endpoint');
        }

        $save('https://gw.fbr.gov.pk/imsp/v1/api/Live/PostData')->assertOk();

        // An allowlisted name that resolves inside is still refused.
        $this->assertNotNull(OutboundUrl::problem('https://localhost/', ['localhost']));
    }

    public function test_request_data_cannot_write_into_another_restaurant(): void
    {
        // Even a careless create($request->all()) lands in the signed-in tenant.
        $customer = Customer::create(['name' => 'Sneaky', 'phone' => '03001234567', 'tenant_id' => $this->other->id]);
        $this->assertSame($this->tenant->id, $customer->fresh()->tenant_id);

        // A row cannot be moved to another tenant afterwards.
        $this->expectException(AuthorizationException::class);
        $customer->update(['tenant_id' => $this->other->id]);
    }

    public function test_a_row_cannot_point_at_another_restaurants_branch(): void
    {
        $foreignBranch = Branch::withoutGlobalScopes()->where('tenant_id', $this->other->id)->firstOrFail();

        $this->expectException(AuthorizationException::class);
        Customer::create(['name' => 'Sneaky', 'phone' => '03001234567', 'branch_id' => $foreignBranch->id]);
    }

    public function test_own_branch_is_accepted(): void
    {
        $ownBranch = Branch::where('tenant_id', $this->tenant->id)->firstOrFail();

        $customer = Customer::create(['name' => 'Fine', 'phone' => '03001234567', 'branch_id' => $ownBranch->id]);

        $this->assertSame($ownBranch->id, $customer->branch_id);
    }
}
