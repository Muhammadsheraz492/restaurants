<?php

namespace Tests\Feature;

use App\Models\SuperAdmin;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * SEC-001 (Horizon only for super admins), SEC-003 (security headers) and
 * SEC-004 (API rate limits per IP and per account, set in .env).
 */
class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Hardening Restaurant',
            'slug' => 'hardening-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@hardening.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);
        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
        RateLimiter::clear('horizon-login:127.0.0.1');
    }

    protected function horizon(?string $email = null, ?string $password = null)
    {
        $headers = $email === null ? [] : ['Authorization' => 'Basic '.base64_encode("{$email}:{$password}")];

        return $this->get('/horizon', $headers);
    }

    public function test_horizon_asks_for_a_super_admin_and_refuses_everyone_else(): void
    {
        SuperAdmin::create(['name' => 'Root', 'email' => 'root@platform.test', 'password' => 'Secret-123!', 'is_active' => true]);
        SuperAdmin::create(['name' => 'Off', 'email' => 'off@platform.test', 'password' => 'Secret-123!', 'is_active' => false]);

        // Nobody signed in: the browser is asked for credentials.
        $this->horizon()->assertStatus(401)->assertHeader('WWW-Authenticate', 'Basic realm="Horizon", charset="UTF-8"');

        // Wrong password, a disabled super admin, a restaurant admin: refused.
        $this->horizon('root@platform.test', 'wrong')->assertStatus(401);
        $this->horizon('off@platform.test', 'Secret-123!')->assertStatus(401);
        $this->horizon('admin@hardening.test', 'password')->assertStatus(401);

        // The super admin gets in.
        $this->horizon('root@platform.test', 'Secret-123!')->assertOk();
    }

    public function test_horizon_sign_in_attempts_are_limited(): void
    {
        foreach (range(1, 5) as $_) {
            $this->horizon('root@platform.test', 'wrong')->assertStatus(401);
        }

        $this->horizon('root@platform.test', 'wrong')->assertStatus(429)->assertHeader('Retry-After');
    }

    public function test_every_response_carries_the_security_headers(): void
    {
        foreach (['/login', '/api/v1/me'] as $uri) {
            $response = $this->get('http://localhost'.$uri, ['Accept' => 'application/json']);

            $csp = (string) $response->headers->get('Content-Security-Policy');
            $this->assertStringContainsString("default-src 'self'", $csp, $uri);
            $this->assertStringContainsString("script-src 'self'", $csp, $uri);
            $this->assertStringNotContainsString("'unsafe-eval'", $csp, $uri);
            $this->assertStringContainsString("object-src 'none'", $csp, $uri);
            $this->assertStringContainsString("frame-ancestors 'self'", $csp, $uri);

            $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
            $this->assertStringContainsString('camera=()', (string) $response->headers->get('Permissions-Policy'));
            $response->assertHeaderMissing('Strict-Transport-Security'); // plain http in tests
        }

        // Over https, browsers are told to stay on https.
        $this->get('https://localhost/login')->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
    }

    public function test_each_account_has_its_own_api_allowance(): void
    {
        config(['security.rate_limits.per_user' => 3, 'security.rate_limits.per_ip' => 1000]);

        foreach (range(1, 3) as $_) {
            $this->actingAs($this->user, 'user')->getJson('/api/v1/me')->assertOk();
        }

        $this->actingAs($this->user, 'user')->getJson('/api/v1/me')
            ->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertJsonPath('message', fn ($message) => str_starts_with($message, 'Too many requests. Try again in'));
    }

    public function test_each_ip_has_its_own_api_allowance(): void
    {
        config(['security.rate_limits.per_ip' => 2, 'security.rate_limits.per_user' => 1000]);

        $this->getJson('/api/v1/me')->assertStatus(401);
        $this->getJson('/api/v1/me')->assertStatus(401);

        // A third request from the same IP is refused, whoever sends it.
        $this->getJson('/api/v1/me')->assertStatus(429);
    }
}
