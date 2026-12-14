<?php

namespace Tests\Feature;

use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A supplier's code is the next in the SUP- sequence, always made by the
 * server. The form has no box for it, and a code sent anyway is not taken.
 */
class SupplierCodeTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Supplier Code Restaurant',
            'slug' => 'supplier-code',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@supplier-code.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($tenant->id);

        $this->user = User::where('tenant_id', $tenant->id)->firstOrFail();
    }

    protected function create(array $payload)
    {
        return $this->actingAs($this->user, 'user')->postJson('/api/v1/purchasing/suppliers', $payload);
    }

    public function test_a_supplier_saved_with_just_a_name_gets_the_next_code(): void
    {
        // This used to fail with HTTP 500 ("Undefined array key code").
        $this->create(['name' => 'Metro'])->assertCreated()->assertJsonPath('data.code', 'SUP-00001');
        $this->create(['name' => 'Makro'])->assertCreated()->assertJsonPath('data.code', 'SUP-00002');
    }

    public function test_a_typed_code_is_ignored_on_create_and_on_update(): void
    {
        $id = $this->create(['name' => 'Metro', 'code' => 'MY-CODE'])
            ->assertCreated()
            ->assertJsonPath('data.code', 'SUP-00001')
            ->json('data.id');

        $this->actingAs($this->user, 'user')
            ->putJson("/api/v1/purchasing/suppliers/{$id}", ['name' => 'Metro', 'code' => 'CHANGED'])
            ->assertOk()
            ->assertJsonPath('data.code', 'SUP-00001');

        $this->assertSame('SUP-00001', Supplier::find($id)->code);
    }

    public function test_a_supplier_name_is_used_once(): void
    {
        $metro = $this->create(['name' => 'Metro'])->assertCreated()->json('data.id');
        $makro = $this->create(['name' => 'Makro'])->assertCreated()->json('data.id');

        // Case does not make it a different supplier.
        $this->create(['name' => 'METRO'])->assertStatus(422)->assertJsonValidationErrors('name');

        // Renaming onto another supplier's name is refused; keeping your own is not.
        $this->actingAs($this->user, 'user')->putJson("/api/v1/purchasing/suppliers/{$makro}", ['name' => 'Metro'])
            ->assertStatus(422)->assertJsonValidationErrors('name');
        $this->actingAs($this->user, 'user')->putJson("/api/v1/purchasing/suppliers/{$metro}", ['name' => 'Metro'])
            ->assertOk();
    }
}
