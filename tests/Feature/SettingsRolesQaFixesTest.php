<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Tenant;
use App\Models\User;
use App\Services\BrandingService;
use App\Services\FeatureService;
use App\Services\PermissionService;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Settings and Roles & permissions issues as QA found them (SET-005 and
 * RBAC-005 are screen-only).
 */
class SettingsRolesQaFixesTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Settings Restaurant',
            'slug' => 'settings-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@settings.test',
            'admin_password' => 'password',
        ]);
        app(TenantContext::class)->set($this->tenant->id);
        $this->admin = User::where('tenant_id', $this->tenant->id)->firstOrFail();
    }

    protected function userWithRole(string $role): User
    {
        $user = User::create([
            'tenant_id' => $this->tenant->id, 'branch_id' => Branch::firstOrFail()->id,
            'name' => ucfirst($role), 'email' => "{$role}@settings.test", 'password' => 'password', 'is_active' => true,
        ]);
        app(PermissionService::class)->assignRoles($user, [$role]);

        return $user;
    }

    protected function previewRows(): array
    {
        return collect($this->actingAs($this->admin, 'user')->getJson('/api/v1/settings/appearance/receipt-preview')
            ->assertOk()->json('data.directives'))->all();
    }

    /* ---- SET-001 --------------------------------------------------------- */

    public function test_the_receipt_preview_prints_the_saved_footer(): void
    {
        $this->actingAs($this->admin, 'user')->putJson('/api/v1/settings/appearance/receipt', [
            'header_lines' => ['QA-NTN 1234567-8'], 'footer' => 'QA footer short',
        ])->assertOk();

        $texts = collect($this->previewRows())->pluck('text')->filter()->all();
        $this->assertContains('QA-NTN 1234567-8', $texts);
        $this->assertContains('QA footer short', $texts);
        $this->assertNotContains('Thank you!', $texts);
    }

    public function test_the_receipt_prints_every_footer_line_in_order(): void
    {
        $this->actingAs($this->admin, 'user')->putJson('/api/v1/settings/appearance/receipt', [
            'footer_lines' => ['Thank you for coming', '', 'Wi-Fi: guest / 12345', 'No refunds after 24h'],
        ])
            ->assertOk()
            ->assertJsonPath('data.receipt.footer_lines', ['Thank you for coming', 'Wi-Fi: guest / 12345', 'No refunds after 24h'])
            ->assertJsonPath('data.receipt.footer', 'Thank you for coming');

        $footer = collect($this->previewRows())
            ->where('section', 'footer')
            ->pluck('text')
            ->filter()
            ->values()
            ->all();

        // The restaurant's lines, then the software credit to close the paper.
        $this->assertSame(['Thank you for coming', 'Wi-Fi: guest / 12345', 'No refunds after 24h', config('pos.receipt.credit')], $footer);
    }

    public function test_the_software_credit_closes_every_receipt(): void
    {
        $credit = collect($this->previewRows())->where('field', 'credit')->values();

        $this->assertCount(1, $credit);
        $this->assertSame('Sheraian Limited +923149694668', $credit[0]['text']);
        $this->assertSame('credit', $credit[0]['style']);
    }

    public function test_the_branch_name_can_be_left_off_the_receipt(): void
    {
        $branchRows = fn () => collect($this->previewRows())->where('field', 'branch')->count();

        $this->assertSame(1, $branchRows(), 'The branch name prints by default.');

        $this->actingAs($this->admin, 'user')
            ->putJson('/api/v1/settings/appearance/receipt', ['show_branch' => false])
            ->assertOk()
            ->assertJsonPath('data.receipt.show_branch', false);

        $this->assertSame(0, $branchRows());
    }

    public function test_the_receipt_print_width_defaults_safe_and_can_be_changed(): void
    {
        $as = $this->actingAs($this->admin, 'user');

        // 68mm: inside what every 80mm thermal head can reach.
        $as->getJson('/api/v1/settings/pos')->assertOk()->assertJsonPath('data.pos.print_width_mm', 68);

        $as->putJson('/api/v1/settings/pos', ['print_width_mm' => 72])
            ->assertOk()->assertJsonPath('data.pos.print_width_mm', 72);
        $as->getJson('/api/v1/settings/pos')->assertJsonPath('data.pos.print_width_mm', 72)
            ->assertJsonPath('data.pos.kitchen_dispatch', 'both');

        // Only the widths on offer.
        $as->putJson('/api/v1/settings/pos', ['print_width_mm' => 95])
            ->assertStatus(422)->assertJsonValidationErrors('print_width_mm');
    }

    public function test_footer_lines_are_capped_at_five(): void
    {
        $this->actingAs($this->admin, 'user')->putJson('/api/v1/settings/appearance/receipt', [
            'footer_lines' => ['1', '2', '3', '4', '5', '6'],
        ])->assertUnprocessable()->assertJsonValidationErrors('footer_lines');
    }

    /* ---- SET-002--------------------------------------------------------- */

    public function test_the_sample_receipt_adds_up(): void
    {
        $totals = app(\App\Services\ReceiptRenderer::class)->sample(Branch::firstOrFail())['totals'];

        $this->assertSame(
            $totals['total'],
            $totals['subtotal'] - $totals['discount'] + $totals['tax_exclusive'] + $totals['rounding'],
            'Subtotal - discount + tax + rounding must equal the total',
        );
    }

    /* ---- SET-003 --------------------------------------------------------- */

    public function test_branch_and_user_phones_must_be_real_numbers(): void
    {
        $this->actingAs($this->admin, 'user')->postJson('/api/v1/settings/branches', ['name' => 'QA-PhoneBad', 'phone' => 'abc!!'])
            ->assertStatus(422)->assertJsonValidationErrors('phone');
        $this->actingAs($this->admin, 'user')->postJson('/api/v1/settings/users', [
            'name' => 'QA User', 'email' => 'qa-user@settings.test', 'password' => 'Password-123!', 'phone' => '0------',
        ])->assertStatus(422)->assertJsonValidationErrors('phone');

        $this->actingAs($this->admin, 'user')->postJson('/api/v1/settings/branches', ['name' => 'QA-PhoneGood', 'phone' => '042 3571 1234'])
            ->assertCreated();
    }

    /* ---- SET-004 --------------------------------------------------------- */

    public function test_only_open_branches_count_towards_the_plan(): void
    {
        $this->partialMock(FeatureService::class, fn ($mock) => $mock->shouldReceive('limit')
            ->andReturnUsing(fn ($tenant, $key) => $key === 'max_branches' ? 2 : null));
        $post = fn (string $name) => $this->actingAs($this->admin, 'user')->postJson('/api/v1/settings/branches', ['name' => $name]);

        $second = $post('QA-Second')->assertCreated()->json('data.id');
        $post('QA-Third')->assertStatus(422)
            ->assertJsonValidationErrors(['max_branches' => 'Your plan allows 2 branches. Upgrade the plan to add more.']);

        // A closed branch frees its slot...
        Branch::whereKey($second)->update(['is_active' => false]);
        $third = $post('QA-Third')->assertCreated()->json('data.id');

        // ...so it cannot be re-opened past the limit, but can be deleted.
        $this->actingAs($this->admin, 'user')->postJson("/api/v1/settings/branches/{$second}/restore")->assertStatus(422);
        // Run 2: nor by editing it and switching "Open for business" on.
        $this->actingAs($this->admin, 'user')->putJson("/api/v1/settings/branches/{$second}", ['name' => 'QA-Second', 'is_active' => true])
            ->assertStatus(422)->assertJsonValidationErrors('max_branches');
        $this->assertFalse((bool) Branch::find($second)->is_active);
        // Editing it while it stays closed is fine.
        $this->actingAs($this->admin, 'user')->putJson("/api/v1/settings/branches/{$second}", ['name' => 'QA-Second Renamed', 'is_active' => false])->assertOk();
        $this->actingAs($this->admin, 'user')->deleteJson("/api/v1/settings/branches/{$second}")->assertOk();
        $this->assertNull(Branch::find($second));
        $this->assertNotNull(Branch::find($third));
    }

    /* ---- SET-006 --------------------------------------------------------- */

    public function test_a_custom_role_keeps_the_name_as_typed(): void
    {
        $this->actingAs($this->admin, 'user')->postJson('/api/v1/settings/roles', [
            'name' => 'QA-Role Accountant', 'permissions' => ['dashboard.view'],
        ])->assertCreated()->assertJsonPath('data.label', 'QA-Role Accountant');

        $labels = collect($this->actingAs($this->admin, 'user')->getJson('/api/v1/settings/roles')->json('data'))->pluck('label');
        $this->assertContains('QA-Role Accountant', $labels);
        // Built-in roles still read nicely.
        $this->assertContains('Kitchen', $labels);
    }

    /* ---- RBAC-004 -------------------------------------------------------- */

    public function test_a_manager_can_pick_a_cashier_on_the_drawer_screen(): void
    {
        $manager = $this->userWithRole('manager');
        $this->userWithRole('cashier');

        $names = collect($this->actingAs($manager, 'user')->getJson('/api/v1/register/staff')->assertOk()->json('data'))->pluck('name');
        $this->assertContains('Cashier', $names);

        // A cashier does not open drawers, so gets no staff list.
        $this->actingAs(User::where('email', 'cashier@settings.test')->firstOrFail(), 'user')
            ->getJson('/api/v1/register/staff')->assertForbidden();
    }

    /* ---- RBAC-006 -------------------------------------------------------- */

    public function test_the_rider_staff_list_is_for_rider_setup_only(): void
    {
        foreach (['waiter', 'cashier'] as $role) {
            $this->actingAs($this->userWithRole($role), 'user')->getJson('/api/v1/delivery/rider-employees')->assertForbidden();
        }
        $this->actingAs($this->admin, 'user')->getJson('/api/v1/delivery/rider-employees')->assertOk();
    }

    public function test_a_new_waiter_sends_orders_but_does_not_take_payment(): void
    {
        $cashier = $this->userWithRole('cashier');
        // The cashier's own order: they may only charge their own.
        $order = \App\Models\Order::create([
            'tenant_id' => $this->tenant->id, 'branch_id' => Branch::firstOrFail()->id, 'cashier_id' => $cashier->id,
            'order_number' => 1, 'order_type' => 'takeaway', 'status' => 'open',
        ]);
        $pay = fn (User $user) => $this->actingAs($user, 'user')->withHeader('Idempotency-Key', uniqid())
            ->postJson("/api/v1/orders/{$order->id}/pay", ['payments' => []]);

        $waiter = $this->userWithRole('waiter');
        $this->assertTrue($waiter->can('pos.register.sell'), 'A waiter still rings up and sends orders');
        $pay($waiter)->assertForbidden();

        // A cashier is let through to the payment itself (refused here only for
        // having nothing to pay with).
        $this->assertNotSame(403, $pay($cashier)->status());
    }

    public function test_a_new_kitchen_role_sees_recipes_and_stock_without_the_money(): void
    {
        $item = \App\Models\MenuItem::create(['tenant_id' => $this->tenant->id, 'name' => 'Zinger', 'is_active' => true, 'is_available' => true]);
        \App\Models\MenuItemVariant::create(['tenant_id' => $this->tenant->id, 'menu_item_id' => $item->id, 'name' => 'Regular', 'price' => 65000, 'is_default' => true, 'is_active' => true]);
        \App\Models\InventoryItem::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Flour', 'sku' => 'FLOUR',
            'base_unit_id' => \App\Models\Unit::where('code', 'g')->value('id'), 'cost_per_base_unit' => 2, 'on_hand_base' => 1000, 'is_active' => true,
        ]);
        $kitchen = $this->userWithRole('kitchen');

        $recipe = $this->actingAs($kitchen, 'user')->getJson('/api/v1/catalogue/recipes')->assertOk()->json('data.0');
        $this->assertSame('Zinger', $recipe['menu_item']);
        $this->assertNull($recipe['price']);
        $stock = $this->actingAs($kitchen, 'user')->getJson('/api/v1/inventory/stock')->assertOk();
        $this->assertSame(1000, (int) $stock->json('data.0.on_hand_base'));
        $this->assertNull($stock->json('data.0.value'));
        $this->assertNull($stock->json('data.0.cost_per_base_unit'));

        // Someone with "Costs & margins" sees the figures.
        $this->assertSame(65000, $this->actingAs($this->admin, 'user')->getJson('/api/v1/catalogue/recipes')->json('data.0.price'));
        $this->assertSame(2000, $this->actingAs($this->admin, 'user')->getJson('/api/v1/inventory/stock')->json('data.0.value'));
    }

    public function test_whoever_may_edit_recipes_can_open_the_recipe_editor(): void
    {
        // Recipes on, but neither the Units nor the Inventory screen.
        $role = \Spatie\Permission\Models\Role::create(['name' => 'Recipe Writer', 'guard_name' => 'web', 'is_system' => false, 'tenant_id' => $this->tenant->id]);
        $role->syncPermissions(['catalogue.recipes.view', 'catalogue.recipes.edit']);
        $user = $this->userWithRole('Recipe Writer');

        // What the editor loads when it opens.
        $this->actingAs($user, 'user')->getJson('/api/v1/catalogue/units')->assertOk();
        $this->actingAs($user, 'user')->getJson('/api/v1/catalogue/inventory-items')->assertOk();
        $this->actingAs($user, 'user')->getJson('/api/v1/catalogue/recipes?state=missing')->assertOk();

        // Reading the lists is not changing them.
        $this->actingAs($user, 'user')->postJson('/api/v1/catalogue/units', ['name' => 'X', 'code' => 'x'])->assertForbidden();
    }

    public function test_existing_roles_keep_payment_and_costs_when_the_permissions_arrive(): void
    {
        // An install from before the split: the new permissions do not exist yet.
        \Spatie\Permission\Models\Permission::whereIn('name', ['pos.payment.take', 'catalogue.costs.view'])->delete();
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $waiter = $this->userWithRole('waiter');
        $kitchen = $this->userWithRole('kitchen');

        app(PermissionService::class)->syncCatalogue();
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        $this->assertTrue($waiter->fresh()->can('pos.payment.take'), 'A waiter who could charge still can');
        $this->assertTrue($kitchen->fresh()->can('catalogue.costs.view'), 'A kitchen that saw costs still does');
    }

    /* ---- RBAC-007 -------------------------------------------------------- */

    public function test_the_manager_role_is_the_branch_owner_with_everything_but_branches(): void
    {
        $role = collect($this->actingAs($this->admin, 'user')->getJson('/api/v1/settings/roles')->assertOk()->json('data'))
            ->firstWhere('name', 'manager');

        $this->assertSame('Branch owner', $role['label']);
        $this->assertSame('Full access to everything in their assigned branches, except managing branches.', $role['description']);

        // Every permission except the Branches screen.
        $owner = $this->userWithRole('manager');
        foreach (\App\Support\Permissions::all() as $permission) {
            $this->assertSame(! str_starts_with($permission, 'settings.branches.'), $owner->can($permission), $permission);
        }
    }

    public function test_an_old_built_in_description_is_brought_up_to_date(): void
    {
        $role = \Spatie\Permission\Models\Role::where('name', 'manager')->where('tenant_id', $this->tenant->id)->firstOrFail();
        $role->update(['description' => 'Runs the restaurant day to day — sales, stock, staff and reports. Cannot manage logins.']);
        $this->artisan('permissions:assign')->assertSuccessful();
        $this->assertSame('Full access to everything in their assigned branches, except managing branches.', $role->fresh()->description);

        // A description an admin wrote is theirs.
        $role->update(['description' => 'Our area manager']);
        $this->artisan('permissions:assign')->assertSuccessful();
        $this->assertSame('Our area manager', $role->fresh()->description);
    }

    public function test_a_branch_owner_cannot_give_themselves_or_anyone_more(): void
    {
        $owner = $this->userWithRole('manager');
        $as = fn () => $this->actingAs($owner, 'user');
        $roles = collect($as()->getJson('/api/v1/settings/roles')->assertOk()->json('data'));
        $ownerRole = $roles->firstWhere('name', 'manager');
        $adminRole = $roles->firstWhere('name', 'admin');

        // Adding the Branches screen to their own role, or to a new one.
        $as()->putJson("/api/v1/settings/roles/{$ownerRole['id']}", ['permissions' => [...$ownerRole['permissions'], 'settings.branches.view']])
            ->assertStatus(422)->assertJsonValidationErrors('permissions');
        $as()->postJson('/api/v1/settings/roles', ['name' => 'QA-Sneaky', 'permissions' => ['settings.branches.view']])
            ->assertStatus(422)->assertJsonValidationErrors('permissions');
        // The Admin role, and admins' logins, are the admin's.
        $as()->putJson("/api/v1/settings/roles/{$adminRole['id']}", ['description' => 'Mine now'])->assertStatus(422);
        $as()->postJson('/api/v1/settings/users', [
            'name' => 'QA-New Admin', 'email' => 'newadmin@settings.test', 'password' => 'Password-123!', 'roles' => ['admin'],
            'branch_ids' => [Branch::firstOrFail()->id],
        ])->assertStatus(422)->assertJsonValidationErrors('roles');
        $as()->deleteJson("/api/v1/settings/users/{$this->admin->id}")->assertStatus(422)->assertJsonValidationErrors('user');

        // What they hold, they can hand out: a cashier login and a cashier-like role.
        $as()->postJson('/api/v1/settings/users', [
            'name' => 'QA-Cashier', 'email' => 'qacashier@settings.test', 'password' => 'Password-123!', 'roles' => ['cashier'],
            'branch_ids' => [Branch::firstOrFail()->id],
        ])->assertCreated();
        $as()->postJson('/api/v1/settings/roles', ['name' => 'QA-Till', 'permissions' => ['pos.register.view', 'pos.register.sell']])->assertCreated();
    }
}
