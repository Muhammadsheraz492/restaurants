<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A freshly created record answers with what was actually stored — including
 * the defaults the database filled in — so the screen never shows a new tax
 * or category as inactive until it is reloaded.
 */
class CatalogueCreateResponseTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Catalogue Restaurant',
            'slug' => 'catalogue-create',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@catalogue-create.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($tenant->id);
        $this->user = User::where('tenant_id', $tenant->id)->firstOrFail();
    }

    public function test_a_new_tax_and_category_come_back_active(): void
    {
        $this->actingAs($this->user, 'user')->postJson('/api/v1/catalogue/taxes', ['name' => 'GST 5', 'rate' => 5])
            ->assertCreated()->assertJsonPath('data.is_active', true);

        $this->actingAs($this->user, 'user')->postJson('/api/v1/catalogue/categories', ['name' => 'Desserts'])
            ->assertCreated()->assertJsonPath('data.is_active', true);
    }

    public function test_a_new_branch_comes_back_active(): void
    {
        $this->actingAs($this->user, 'user')->postJson('/api/v1/settings/branches', ['name' => 'Second Kitchen'])
            ->assertCreated()->assertJsonPath('data.is_active', true);
    }
}
