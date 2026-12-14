<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\DeliveryZone;
use App\Models\Employee;
use App\Models\Order;
use App\Models\Tenant;
use App\Models\User;
use App\Services\EmployeeOnboardingService;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * CUS-001, CUS-002, CUS-004, CUS-005 as QA found them on the Customers and
 * Zones & riders screens.
 */
class CustomersDeliverySetupTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Delivery Setup Restaurant',
            'slug' => 'delivery-setup-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@delivery-setup.test',
            'admin_password' => 'password',
        ]);
        app(TenantContext::class)->set($this->tenant->id);
        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
    }

    protected function zone(array $data)
    {
        return $this->actingAs($this->user, 'user')->postJson('/api/v1/delivery/zones', $data + [
            'delivery_fee' => 10_000, 'eta_minutes' => 30, 'is_active' => true,
        ]);
    }

    public function test_a_customer_phone_must_be_a_real_number(): void
    {
        // QA's cases: letters, and a 3-digit number.
        foreach (['abc-xyz', '123'] as $phone) {
            $this->actingAs($this->user, 'user')
                ->postJson('/api/v1/customers', ['name' => "QA {$phone}", 'phone' => $phone])
                ->assertStatus(422)->assertJsonValidationErrors('phone');
        }

        // Spaces, dashes and a country code are fine.
        foreach (['0300 1234567', '+92-321-7654321'] as $phone) {
            $this->actingAs($this->user, 'user')
                ->postJson('/api/v1/customers', ['name' => "OK {$phone}", 'phone' => $phone])
                ->assertCreated();
        }
        $this->assertSame(2, Customer::count());
    }

    public function test_the_tills_quick_create_checks_the_phone_too(): void
    {
        // The POS Customer dialog creates through the phone lookup.
        $this->actingAs($this->user, 'user')
            ->postJson('/api/v1/customers/lookup', ['phone' => 'abc-xyz', 'create' => true, 'name' => 'Bad'])
            ->assertStatus(422)
            ->assertJsonPath('errors.phone.0', 'Enter a real phone number, e.g. 0300 1234567 or +92 300 1234567.');

        // Searching with part of a number is still just a search.
        $this->actingAs($this->user, 'user')
            ->postJson('/api/v1/customers/lookup', ['phone' => '0300'])
            ->assertOk()->assertJsonPath('meta.found', false);

        $this->actingAs($this->user, 'user')
            ->postJson('/api/v1/customers/lookup', ['phone' => '0300 1234567', 'create' => true, 'name' => 'Good'])
            ->assertOk()->assertJsonPath('meta.found', true);

        $this->assertSame(1, Customer::count());
    }

    public function test_a_number_with_the_country_code_is_the_same_customer(): void
    {
        $as = fn () => $this->actingAs($this->user, 'user');
        $as()->postJson('/api/v1/customers', ['name' => 'QA-Customer One', 'phone' => '03001234567'])->assertCreated();
        $two = $as()->postJson('/api/v1/customers', ['name' => 'QA-Customer Two', 'phone' => '0300 7654321'])->assertCreated()->json('data.id');

        // Run 2: +92 300 1234567 is the number already on file.
        $as()->postJson('/api/v1/customers', ['name' => 'QA2-C-Cust-IntlDup', 'phone' => '+92 300 1234567'])
            ->assertStatus(422)->assertJsonValidationErrors('phone');
        $as()->postJson('/api/v1/customers', ['name' => 'QA2-C-Cust-0092', 'phone' => '0092 300 1234567'])
            ->assertStatus(422)->assertJsonValidationErrors('phone');

        // At the till the +92 form finds and attaches the existing customer.
        $as()->postJson('/api/v1/customers/lookup', ['phone' => '+92 300 7654321', 'create' => true, 'name' => 'QA2-C-POS-IntlDup'])
            ->assertOk()->assertJsonPath('meta.found', true)->assertJsonPath('data.id', $two);

        // A new number given with the country code is stored in the national form.
        $as()->postJson('/api/v1/customers', ['name' => 'QA2-New', 'phone' => '+92-321-5550000'])
            ->assertCreated()->assertJsonPath('data.phone', '03215550000');
        $this->assertSame(3, Customer::count());
    }

    public function test_a_zone_name_already_in_use_is_refused(): void
    {
        $this->zone(['name' => 'Zone A'])->assertCreated();

        $this->zone(['name' => 'Zone A', 'delivery_fee' => 8_000])
            ->assertStatus(422)->assertJsonValidationErrors('name');
        $this->zone(['name' => 'zone a'])
            ->assertStatus(422)->assertJsonValidationErrors('name');
    }

    public function test_an_unused_zone_can_be_deleted_and_a_used_one_cannot(): void
    {
        $unused = $this->zone(['name' => 'Typo Zone'])->json('data.id');
        $this->actingAs($this->user, 'user')->deleteJson("/api/v1/delivery/zones/{$unused}")->assertOk();
        $this->assertNull(DeliveryZone::find($unused));

        // A zone an order already used keeps its history: deactivate instead.
        $used = $this->zone(['name' => 'Busy Zone'])->json('data.id');
        Order::create([
            'tenant_id' => $this->tenant->id, 'order_number' => 1, 'order_type' => 'delivery',
            'status' => 'completed', 'delivery_zone_id' => $used,
        ]);
        $this->actingAs($this->user, 'user')->deleteJson("/api/v1/delivery/zones/{$used}")->assertStatus(422);
        $this->assertNotNull(DeliveryZone::find($used));
    }

    public function test_a_delivery_fee_has_a_sensible_maximum(): void
    {
        // QA's Rs 9,999,999,999 fee.
        $this->zone(['name' => 'Huge', 'delivery_fee' => 999_999_999_900])
            ->assertStatus(422)->assertJsonValidationErrors('delivery_fee');
    }

    public function test_an_employee_who_is_already_a_rider_gets_a_plain_message(): void
    {
        $employee = app(EmployeeOnboardingService::class)->createWithSalary(
            ['first_name' => 'Rider', 'last_name' => 'One', 'position' => 'rider', 'employee_type' => 'full_time', 'joining_date' => '2026-01-01'],
            ['pay_type' => 'monthly', 'salary_type' => 'fixed', 'base_amount' => 30_000_00],
            $this->tenant->id,
            null,
        );

        $this->actingAs($this->user, 'user')
            ->postJson('/api/v1/delivery/riders', ['employee_id' => $employee->id, 'vehicle' => 'bike'])
            ->assertCreated();

        $this->actingAs($this->user, 'user')
            ->postJson('/api/v1/delivery/riders', ['employee_id' => $employee->id, 'vehicle' => 'bike'])
            ->assertStatus(422)
            ->assertJsonPath('errors.employee_id.0', 'This employee is already a rider.');
    }
}
