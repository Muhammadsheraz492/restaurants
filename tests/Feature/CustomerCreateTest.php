<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Creating a customer from the back-office form. The code is generated when
 * left blank and must never collide with one already on file, and the phone
 * is the till's key so it is normalised before it is checked for duplicates.
 */
class CustomerCreateTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Customer Test Restaurant',
            'slug' => 'customer-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@customer.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);

        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
    }

    protected function create(array $payload)
    {
        return $this->actingAs($this->user, 'user')->postJson('/api/v1/customers', $payload);
    }

    public function test_phone_and_a_blank_code_are_enough(): void
    {
        $this->create(['phone' => '0300 1234567', 'name' => 'Test Customer QA'])
            ->assertCreated()
            ->assertJsonPath('data.code', 'CUS-00001')
            ->assertJsonPath('data.phone', '03001234567');
    }

    public function test_the_code_is_always_generated_and_a_typed_one_is_ignored(): void
    {
        $this->create(['phone' => '03001111111', 'name' => 'First'])->assertCreated()->assertJsonPath('data.code', 'CUS-00001');

        // The code is the server's to give; a code sent with the request is not taken.
        $this->create(['phone' => '03002222222', 'name' => 'VIP', 'code' => 'VIP'])
            ->assertCreated()
            ->assertJsonPath('data.code', 'CUS-00002');
    }

    public function test_a_generated_code_skips_codes_already_on_file(): void
    {
        $this->create(['phone' => '03001111111', 'name' => 'First'])->assertCreated()->assertJsonPath('data.code', 'CUS-00001');

        // Codes that predate generated-only codes may have no digits ("VIP")
        // or sit ahead of the sequence; both are stepped over, never reused.
        Customer::create(['phone' => '03002222222', 'name' => 'Legacy VIP', 'code' => 'VIP']);
        Customer::create(['phone' => '03003333333', 'name' => 'Legacy ahead', 'code' => 'CUS-00007']);

        $this->create(['phone' => '03004444444', 'name' => 'Next'])
            ->assertCreated()
            ->assertJsonPath('data.code', 'CUS-00008');
    }

    public function test_the_same_phone_written_differently_is_still_a_duplicate(): void
    {
        $this->create(['phone' => '03001234567', 'name' => 'First'])->assertCreated();

        $this->create(['phone' => '0300-123 4567', 'name' => 'Again'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['phone']);
    }

    public function test_phone_is_required(): void
    {
        $this->create(['name' => 'No phone'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['phone']);
    }
}
