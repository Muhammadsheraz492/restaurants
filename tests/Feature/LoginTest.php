<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\AuthController;
use App\Models\User;
use App\Support\AccessCookie;
use App\Support\RememberMe;
use App\Notifications\ResetPasswordNotification;
use App\Services\TenantProvisioningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * The unified sign-in: lockout after repeated failures, "remember me" via a
 * token on the account + httpOnly cookie, disabled accounts, and the
 * forgot/reset password loop.
 */
class LoginTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Login Test Restaurant',
            'slug' => 'login-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@login.test',
            'admin_password' => 'password',
        ]);

        $this->user = User::withoutGlobalScopes()->where('tenant_id', $tenant->id)->firstOrFail();

        RateLimiter::clear('login:admin@login.test|127.0.0.1');
    }

    public function test_valid_credentials_sign_in(): void
    {
        $this->postJson('/api/login', ['email' => 'admin@login.test', 'password' => 'password'])
            ->assertOk()
            ->assertJsonPath('type', 'user')
            ->assertJsonPath('user.email', 'admin@login.test');
    }

    public function test_wrong_password_is_rejected(): void
    {
        $this->postJson('/api/login', ['email' => 'admin@login.test', 'password' => 'nope'])
            ->assertStatus(422)
            ->assertJsonPath('errors.email.0', 'These credentials do not match our records.');
    }

    public function test_account_locks_after_repeated_failures_and_says_how_long(): void
    {
        for ($i = 0; $i < AuthController::MAX_ATTEMPTS; $i++) {
            $this->postJson('/api/login', ['email' => 'admin@login.test', 'password' => 'nope'])->assertStatus(422);
        }

        // Even the RIGHT password is refused while locked.
        $this->postJson('/api/login', ['email' => 'admin@login.test', 'password' => 'password'])
            ->assertStatus(429)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'temporarily locked'));
    }

    public function test_locked_account_shows_the_lockout_message(): void
    {
        $email = env('LOGIN_TEST_LOCKED_EMAIL');
        $password = env('LOGIN_TEST_LOCKED_PASSWORD');

        if (! $email || ! $password) {
            $this->markTestSkipped('No locked test account provided (set LOGIN_TEST_LOCKED_EMAIL / LOGIN_TEST_LOCKED_PASSWORD).');
        }

        RateLimiter::clear('login:'.strtolower($email).'|127.0.0.1');

        for ($i = 0; $i < AuthController::MAX_ATTEMPTS; $i++) {
            $this->postJson('/api/login', ['email' => $email, 'password' => $password])->assertStatus(422);
        }

        $this->postJson('/api/login', ['email' => $email, 'password' => $password])
            ->assertStatus(429)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'temporarily locked'));

        RateLimiter::clear('login:'.strtolower($email).'|127.0.0.1');
    }

    public function test_successful_sign_in_clears_the_failure_count(): void
    {
        for ($i = 0; $i < AuthController::MAX_ATTEMPTS - 1; $i++) {
            $this->postJson('/api/login', ['email' => 'admin@login.test', 'password' => 'nope']);
        }

        $this->postJson('/api/login', ['email' => 'admin@login.test', 'password' => 'password'])->assertOk();

        // The slate is clean: a fresh run of failures is allowed again.
        $this->postJson('/api/login', ['email' => 'admin@login.test', 'password' => 'nope'])->assertStatus(422);
    }

    public function test_inactive_account_cannot_sign_in(): void
    {
        $this->user->forceFill(['is_active' => false])->save();

        $this->postJson('/api/login', ['email' => 'admin@login.test', 'password' => 'password'])
            ->assertStatus(422)
            ->assertJsonPath('errors.email.0', 'This account has been disabled.');
    }

    public function test_remember_me_issues_a_longer_lived_cookie(): void
    {
        $short = $this->postJson('/api/login', ['email' => 'admin@login.test', 'password' => 'password', 'remember' => false])->assertOk();
        $long = $this->postJson('/api/login', ['email' => 'admin@login.test', 'password' => 'password', 'remember' => true])->assertOk();

        // The access token is the same either way — "remember" no longer
        // lengthens the token; it issues an encrypted, httpOnly cookie that
        // survives the browser session instead.
        $this->user->tokens()->pluck('expires_at')->each(
            fn ($expiresAt) => $this->assertTrue($expiresAt->lte(now()->addHours(AuthController::SESSION_HOURS)->addMinute()))
        );

        $shortCookie = $short->getCookie(RememberMe::COOKIE);
        $longCookie = $long->getCookie(RememberMe::COOKIE);

        // No remember cookie when the box is unticked; one that outlives the
        // browser session when it is ticked.
        $this->assertNull($shortCookie?->getValue());
        $this->assertNotNull($longCookie?->getValue());
        $this->assertTrue($longCookie->getMaxAge() > 0);
        $this->assertTrue($longCookie->isHttpOnly());

        // The secret behind the cookie lives on the account, not in the browser.
        $this->assertNotEmpty($this->user->fresh()->getRememberToken());
    }

    public function test_the_remember_cookie_is_redeemed_for_a_fresh_access_token(): void
    {
        $cookie = $this->postJson('/api/login', ['email' => 'admin@login.test', 'password' => 'password', 'remember' => true])
            ->getCookie(RememberMe::COOKIE, false);

        $this->withCredentials()->withUnencryptedCookie(RememberMe::COOKIE, $cookie->getValue())
            ->postJson('/api/login/remember')
            ->assertOk()
            ->assertJsonPath('type', 'user')
            ->assertJsonPath('user.email', 'admin@login.test')
            ->assertJsonMissingPath('token')
            ->assertCookie(AccessCookie::USER, null, false);

        $this->assertCount(2, $this->user->tokens()->get());
    }

    /**
     * A tab opened on a remembered device signs in from the cookie and never
     * asks /v1/me, so the sign-in payload must carry everything /v1/me does —
     * otherwise it paints in the stock theme with no plan modules until
     * someone presses refresh.
     */
    public function test_sign_in_and_remember_payloads_match_the_session_payload(): void
    {
        $login = $this->postJson('/api/login', ['email' => 'admin@login.test', 'password' => 'password', 'remember' => true])->assertOk();

        $remembered = $this->withCredentials()
            ->withUnencryptedCookie(RememberMe::COOKIE, $login->getCookie(RememberMe::COOKIE, false)->getValue())
            ->postJson('/api/login/remember')
            ->assertOk();

        $me = $this->withToken($this->accessToken($login))->getJson('/api/v1/me')->assertOk();

        foreach (['branding', 'modules', 'access', 'subscription', 'features'] as $key) {
            $login->assertJsonPath("tenant.{$key}", $me->json("tenant.{$key}"));
            $remembered->assertJsonPath("tenant.{$key}", $me->json("tenant.{$key}"));
        }

        $this->assertSame($me->json('user'), $login->json('user'));
        $this->assertSame($me->json('user'), $remembered->json('user'));
    }

    public function test_nothing_to_redeem_without_a_cookie(): void
    {
        $this->postJson('/api/login/remember')->assertStatus(401);
    }

    public function test_logging_out_forgets_the_device(): void
    {
        $login = $this->postJson('/api/login', ['email' => 'admin@login.test', 'password' => 'password', 'remember' => true]);
        $cookie = $login->getCookie(RememberMe::COOKIE, false);

        $logout = $this->withToken($this->accessToken($login))->postJson('/api/v1/logout')->assertOk();

        $this->assertEmpty($this->user->fresh()->getRememberToken());
        $this->assertTrue($logout->getCookie(RememberMe::COOKIE, false)->isCleared());

        // The old cookie is dead even if a browser still presents it.
        $this->withCredentials()->withUnencryptedCookie(RememberMe::COOKIE, $cookie->getValue())
            ->postJson('/api/login/remember')
            ->assertStatus(401);
    }

    public function test_a_disabled_account_is_no_longer_remembered(): void
    {
        $cookie = $this->postJson('/api/login', ['email' => 'admin@login.test', 'password' => 'password', 'remember' => true])
            ->getCookie(RememberMe::COOKIE, false);

        $this->user->forceFill(['is_active' => false])->save();

        $this->withCredentials()->withUnencryptedCookie(RememberMe::COOKIE, $cookie->getValue())
            ->postJson('/api/login/remember')
            ->assertStatus(401);
    }

    public function test_a_signed_in_user_can_change_their_own_password(): void
    {
        $token = $this->accessToken($this->postJson('/api/login', ['email' => 'admin@login.test', 'password' => 'password']));
        $other = $this->accessToken($this->postJson('/api/login', ['email' => 'admin@login.test', 'password' => 'password']));

        // Wrong current password → refused, nothing changes.
        $this->withToken($token)->putJson('/api/v1/me/password', [
            'current_password' => 'nope',
            'password' => 'New-password-123',
            'password_confirmation' => 'New-password-123',
        ])->assertStatus(422)->assertJsonValidationErrors(['current_password']);

        $this->withToken($token)->putJson('/api/v1/me/password', [
            'current_password' => 'password',
            'password' => 'New-password-123',
            'password_confirmation' => 'New-password-123',
        ])->assertOk();

        $this->assertTrue(Hash::check('New-password-123', $this->user->fresh()->password));

        // This session keeps working; every other one is signed out. (The
        // guard caches the resolved user between requests in one test, so it
        // is reset before switching tokens.)
        $this->assertCount(1, $this->user->tokens()->get());
        $this->withToken($token)->getJson('/api/v1/me')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withToken($other)->getJson('/api/v1/me')->assertStatus(401);
    }

    public function test_a_signed_in_user_can_update_their_profile(): void
    {
        $token = $this->accessToken($this->postJson('/api/login', [
            'email' => 'admin@login.test',
            'password' => 'password',
        ]));

        $this->withToken($token)
            ->putJson('/api/v1/me/profile', [
                'name' => 'Updated Admin',
                'email' => 'updated-admin@login.test',
            ])
            ->assertOk()
            ->assertJsonPath('user.name', 'Updated Admin')
            ->assertJsonPath('user.email', 'updated-admin@login.test');

        $this->assertSame('Updated Admin', $this->user->fresh()->name);
        $this->assertSame('updated-admin@login.test', $this->user->fresh()->email);
    }

    public function test_forgot_password_emails_a_link_and_reset_sets_the_new_password(): void
    {
        Notification::fake();

        $this->postJson('/api/forgot-password', ['email' => 'Admin@login.test'])
            ->assertOk()
            ->assertJsonPath('message', 'If an account exists for that email, a reset link is on its way.');

        $token = null;
        Notification::assertSentOnDemand(ResetPasswordNotification::class, function ($n) use (&$token) {
            $token = $n->token;

            return $n->email === 'admin@login.test' && str_contains($n->resetUrl(), '/reset-password?token=');
        });

        $this->postJson('/api/reset-password', [
            'email' => 'admin@login.test',
            'token' => $token,
            'password' => 'New-password-123',
            'password_confirmation' => 'New-password-123',
        ])->assertOk();

        $this->assertTrue(Hash::check('New-password-123', $this->user->fresh()->password));
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => 'admin@login.test']);

        $this->postJson('/api/login', ['email' => 'admin@login.test', 'password' => 'New-password-123'])->assertOk();
    }

    public function test_unknown_email_gets_the_same_answer_and_no_email(): void
    {
        Notification::fake();

        $this->postJson('/api/forgot-password', ['email' => 'nobody@login.test'])
            ->assertOk()
            ->assertJsonPath('message', 'If an account exists for that email, a reset link is on its way.');

        Notification::assertNothingSent();
    }

    public function test_bad_or_expired_reset_token_is_refused(): void
    {
        DB::table('password_reset_tokens')->insert([
            'email' => 'admin@login.test',
            'token' => Hash::make('real-token'),
            'created_at' => now()->subHours(2),
        ]);

        $payload = ['email' => 'admin@login.test', 'password' => 'New-password-123', 'password_confirmation' => 'New-password-123'];

        $this->postJson('/api/reset-password', $payload + ['token' => 'wrong-token'])->assertStatus(422);
        $this->postJson('/api/reset-password', $payload + ['token' => 'real-token'])->assertStatus(422);

        $this->assertTrue(Hash::check('password', $this->user->fresh()->password));
    }

    /** The access token a sign-in response set in its httpOnly cookie. */
    protected function accessToken($response, string $cookie = AccessCookie::USER): string
    {
        return Crypt::decryptString($response->getCookie($cookie, false)->getValue());
    }

    /**
     * SEC-008: the access token reaches the browser only as an httpOnly,
     * SameSite=Strict cookie scoped to /api — never in the JSON a script can
     * read — and the app authenticates with it.
     */
    public function test_the_access_token_is_an_http_only_cookie_not_json(): void
    {
        $login = $this->postJson('/api/login', ['email' => 'admin@login.test', 'password' => 'password'])
            ->assertOk()
            ->assertJsonMissingPath('token');

        $cookie = $login->getCookie(AccessCookie::USER, false);
        $this->assertNotNull($cookie, 'Sign-in sets the access cookie.');
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('strict', strtolower((string) $cookie->getSameSite()));
        $this->assertSame('/api', $cookie->getPath());
        $this->assertStringNotContainsString('|', $cookie->getValue(), 'The token is encrypted inside the cookie.');

        $this->withCredentials()
            ->withUnencryptedCookie(AccessCookie::USER, $cookie->getValue())
            ->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('user.email', 'admin@login.test');
    }

    /** A request that does not come from the app cannot ride the cookie (CSRF). */
    public function test_the_access_cookie_is_ignored_without_the_app_header(): void
    {
        $cookie = $this->postJson('/api/login', ['email' => 'admin@login.test', 'password' => 'password'])
            ->getCookie(AccessCookie::USER, false);

        $this->withCredentials()
            ->withUnencryptedCookie(AccessCookie::USER, $cookie->getValue())
            ->getJson('/api/v1/me')
            ->assertStatus(401);
    }

    public function test_logging_out_clears_the_access_cookie(): void
    {
        $login = $this->postJson('/api/login', ['email' => 'admin@login.test', 'password' => 'password']);

        $logout = $this->withToken($this->accessToken($login))->postJson('/api/v1/logout')->assertOk();

        $this->assertTrue($logout->getCookie(AccessCookie::USER, false)->isCleared());
        $this->assertCount(0, $this->user->tokens()->get(), 'The token itself is revoked too.');
    }
}
