<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Tenant;
use App\Models\User;
use App\Services\EmployeeOnboardingService;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A record that belongs to another restaurant must be invisible through every
 * route that takes its id — reading it and writing to it alike.
 *
 * The tenant context is cleared before each request on purpose: in a real
 * request nothing has set it yet when the route's models are bound, and a test
 * that leaves the context from setUp() in place would hide exactly that.
 */
class TenantIsolationTest extends TestCase
{
    use RefreshDatabase;

    protected User $userA;

    protected Tenant $tenantB;

    protected function setUp(): void
    {
        parent::setUp();

        $provision = app(TenantProvisioningService::class);

        $tenantA = $provision->provision([
            'name' => 'Isolation A', 'slug' => 'isolation-a',
            'admin_name' => 'Admin A', 'admin_email' => 'admin@isolation-a.test', 'admin_password' => 'password',
        ]);
        $this->tenantB = $provision->provision([
            'name' => 'Isolation B', 'slug' => 'isolation-b',
            'admin_name' => 'Admin B', 'admin_email' => 'admin@isolation-b.test', 'admin_password' => 'password',
        ]);

        $this->userA = User::withoutGlobalScopes()->where('tenant_id', $tenantA->id)->firstOrFail();
    }

    /** Create a row inside tenant B, as tenant B would. */
    protected function inTenantB(callable $callback): mixed
    {
        return app(TenantContext::class)->runAs($this->tenantB->id, $callback);
    }

    /** Send a request as tenant A with no tenant context left over from the test. */
    protected function asTenantA(string $method, string $uri, array $data = [])
    {
        app(TenantContext::class)->forget();

        return $this->actingAs($this->userA, 'user')->json($method, $uri, $data);
    }

    public function test_another_tenants_customer_cannot_be_read_or_changed(): void
    {
        $customer = $this->inTenantB(fn () => Customer::create(['name' => 'B Customer', 'phone' => '03009990001']));

        $this->asTenantA('GET', "/api/v1/customers/{$customer->id}")->assertNotFound();
        $this->asTenantA('PUT', "/api/v1/customers/{$customer->id}", ['name' => 'Changed', 'phone' => '03009990001'])->assertNotFound();

        $this->assertSame('B Customer', Customer::withoutGlobalScopes()->find($customer->id)->name);
    }

    public function test_another_tenants_category_cannot_be_changed(): void
    {
        $category = $this->inTenantB(fn () => Category::create(['name' => 'B Category']));

        $this->asTenantA('PUT', "/api/v1/catalogue/categories/{$category->id}", ['name' => 'Changed'])->assertNotFound();

        $this->assertSame('B Category', Category::withoutGlobalScopes()->find($category->id)->name);
    }

    public function test_another_tenants_staff_login_cannot_be_read_or_changed(): void
    {
        $userB = User::withoutGlobalScopes()->where('tenant_id', $this->tenantB->id)->firstOrFail();
        $passwordBefore = $userB->password;

        $this->asTenantA('GET', "/api/v1/settings/users/{$userB->id}")->assertNotFound();
        $this->asTenantA('PUT', "/api/v1/settings/users/{$userB->id}", ['name' => 'Changed', 'password' => 'Something123!'])->assertNotFound();

        $userB->refresh();
        $this->assertSame($passwordBefore, $userB->password);
        $this->assertNotSame('Changed', $userB->name);
    }

    public function test_another_tenants_branch_cannot_be_read(): void
    {
        $branchB = $this->inTenantB(fn () => \App\Models\Branch::query()->firstOrFail());

        $this->asTenantA('GET', "/api/v1/settings/branches/{$branchB->id}")->assertNotFound();
    }

    public function test_another_tenants_ids_do_not_pass_validation(): void
    {
        $employee = $this->inTenantB(fn () => app(EmployeeOnboardingService::class)->createWithSalary(
            ['first_name' => 'Bilal', 'last_name' => 'B', 'position' => 'waiter', 'employee_type' => 'full_time', 'joining_date' => '2026-01-01'],
            ['pay_type' => 'monthly', 'salary_type' => 'fixed', 'base_amount' => 30_000_00],
            $this->tenantB->id,
            null,
        ));
        $cashierB = User::withoutGlobalScopes()->where('tenant_id', $this->tenantB->id)->firstOrFail();

        $this->asTenantA('POST', '/api/v1/hr/advances', ['employee_id' => $employee->id, 'amount' => 1000])
            ->assertStatus(422)->assertJsonValidationErrors('employee_id');

        $this->asTenantA('POST', '/api/v1/hr/payroll', [
            'period_start' => '2026-08-01', 'period_end' => '2026-08-31', 'employee_ids' => [$employee->id],
        ])->assertStatus(422)->assertJsonValidationErrors('employee_ids.0');

        $this->asTenantA('POST', '/api/v1/register/sessions', ['cashier_id' => $cashierB->id, 'opening_float' => 0])
            ->assertStatus(422)->assertJsonValidationErrors('cashier_id');
    }

    public function test_an_email_is_unique_per_restaurant_not_across_them(): void
    {
        $this->asTenantA('POST', '/api/v1/settings/users', [
            'name' => 'Shared Person', 'email' => 'admin@isolation-b.test', 'password' => 'Password-123!',
        ])->assertCreated();

        $this->asTenantA('POST', '/api/v1/settings/users', [
            'name' => 'Twin', 'email' => 'admin@isolation-b.test', 'password' => 'Password-123!',
        ])->assertStatus(422)->assertJsonValidationErrors('email');

        $this->postJson('/api/login', ['email' => 'admin@isolation-b.test', 'password' => 'Password-123!'])
            ->assertOk()->assertJsonPath('user.name', 'Shared Person');
    }

    public function test_own_records_still_resolve(): void
    {
        $category = app(TenantContext::class)->runAs($this->userA->tenant_id, fn () => Category::create(['name' => 'A Category']));

        $this->asTenantA('PUT', "/api/v1/catalogue/categories/{$category->id}", ['name' => 'Renamed'])->assertOk();

        $this->assertSame('Renamed', Category::withoutGlobalScopes()->find($category->id)->name);
    }
}