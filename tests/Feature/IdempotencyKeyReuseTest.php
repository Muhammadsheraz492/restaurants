<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * CAT-016: an Idempotency-Key belongs to one request. Repeating the request
 * replays its result; the same key with a different request is refused
 * instead of silently replaying the first result.
 */
class IdempotencyKeyReuseTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Idempotency Restaurant',
            'slug' => 'idempotency-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@idempotency.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);
        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
    }

    protected function create(string $key, array $body)
    {
        return $this->actingAs($this->user, 'user')
            ->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/catalogue/categories', $body);
    }

    public function test_the_same_request_replays_and_a_different_one_is_refused(): void
    {
        $body = ['name' => 'QA5-Idem Api', 'parent_id' => null, 'sort_order' => 0, 'is_active' => false];

        $first = $this->create('K-1', $body)->assertCreated();

        // Same key, same body: the first result again, nothing new created.
        $this->create('K-1', $body)
            ->assertCreated()
            ->assertHeader('Idempotent-Replayed', 'true')
            ->assertJsonPath('data.id', $first->json('data.id'));

        // Same key, different body: refused, and not reported as a success.
        $this->create('K-1', [...$body, 'name' => 'QA5-Idem Api2'])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'This Idempotency-Key was already used for a different request. Send a new key for a new request.');

        $this->assertSame(1, Category::where('name', 'like', 'QA5-Idem Api%')->count());
    }

    public function test_a_failed_request_can_be_corrected_and_retried_with_the_same_key(): void
    {
        $this->create('K-2', ['name' => ''])->assertUnprocessable();

        $this->create('K-2', ['name' => 'Corrected', 'is_active' => true])->assertCreated();

        $this->assertSame(1, Category::where('name', 'Corrected')->count());
    }
}
