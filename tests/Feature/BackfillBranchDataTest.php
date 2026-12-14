<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * branch:backfill - rows left with no branch after the branch columns were
 * added get the restaurant's default branch, except where an empty branch
 * means something.
 */
class BackfillBranchDataTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected Branch $main;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Backfill Restaurant', 'slug' => 'backfill-test',
            'admin_name' => 'Admin', 'admin_email' => 'admin@backfill.test', 'admin_password' => 'password',
        ]);
        app(TenantContext::class)->set($this->tenant->id);
        $this->main = Branch::where('tenant_id', $this->tenant->id)->firstOrFail();
    }

    /** An order and a customer saved before the branch columns existed. */
    protected function legacyRows(): array
    {
        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'branch_id' => $this->main->id, 'order_number' => 1001,
            'order_type' => Order::TYPE_TAKEAWAY, 'status' => Order::STATUS_COMPLETED,
            'cashier_id' => User::where('tenant_id', $this->tenant->id)->value('id'),
            'subtotal' => 100, 'discount_total' => 0, 'tax_total' => 0, 'total' => 100, 'completed_at' => now(),
        ]);
        $customer = Customer::create(['tenant_id' => $this->tenant->id, 'name' => 'Old Customer', 'phone' => '03001112222']);

        DB::table('orders')->where('id', $order->id)->update(['branch_id' => null]);
        DB::table('customers')->where('id', $customer->id)->update(['branch_id' => null]);

        return [$order->id, $customer->id];
    }

    protected function branchOf(string $table, int|string $id): ?int
    {
        $value = DB::table($table)->where('id', $id)->value('branch_id');

        return $value === null ? null : (int) $value;
    }

    public function test_a_one_branch_restaurant_gets_its_branch_everywhere_but_settings(): void
    {
        [$order, $customer] = $this->legacyRows();
        $settingsWithoutBranch = DB::table('settings')->where('tenant_id', $this->tenant->id)->whereNull('branch_id')->count();
        $this->assertGreaterThan(0, $settingsWithoutBranch);

        // A dry run reports and writes nothing.
        $this->artisan('branch:backfill', ['--dry-run' => true])->assertSuccessful();
        $this->assertNull($this->branchOf('orders', $order));

        $this->artisan('branch:backfill')->assertSuccessful();

        $this->assertSame($this->main->id, $this->branchOf('orders', $order));
        // Shared-when-empty is the same as the only branch here.
        $this->assertSame($this->main->id, $this->branchOf('customers', $customer));
        // Restaurant-wide settings stay restaurant-wide.
        $this->assertSame($settingsWithoutBranch, DB::table('settings')->where('tenant_id', $this->tenant->id)->whereNull('branch_id')->count());
    }

    public function test_a_login_saved_as_all_branches_gets_the_main_branch_and_can_work_again(): void
    {
        // SET-007 on the server: a cashier saved with Branch = "All branches".
        $cashier = User::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Cashier', 'email' => 'cashier@backfill.test',
            'password' => 'password', 'is_active' => true,
        ]);
        app(\App\Services\PermissionService::class)->assignRoles($cashier, ['cashier']);
        DB::table('users')->where('id', $cashier->id)->update(['branch_id' => null, 'current_branch_id' => null]);
        DB::table('branch_user')->where('user_id', $cashier->id)->delete();
        $this->assertTrue($cashier->fresh()->accessibleBranches()->isEmpty(), 'locked out before');

        $this->artisan('branch:backfill')->expectsOutputToContain('Gave branch access to')->assertSuccessful();

        $cashier = $cashier->fresh();
        $this->assertSame($this->main->id, (int) $cashier->branch_id);
        $this->assertSame($this->main->id, (int) $cashier->current_branch_id);
        $this->assertTrue(DB::table('branch_user')->where('user_id', $cashier->id)->where('branch_id', $this->main->id)->exists());
        $this->assertSame([$this->main->id], $cashier->accessibleBranches()->pluck('id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_restaurant_wide_payroll_and_attendance_settings_keep_no_branch(): void
    {
        // The restaurant-wide rows every branch falls back to.
        $payroll = \App\Models\PayrollSetting::forTenant($this->tenant->id);
        $attendance = \App\Models\AttendanceSetting::forTenant($this->tenant->id);
        $this->assertNull($payroll->branch_id);
        $this->assertNull($attendance->branch_id);

        $this->artisan('branch:backfill')->assertSuccessful();

        $this->assertNull($payroll->fresh()->branch_id);
        $this->assertNull($attendance->fresh()->branch_id);
    }

    public function test_a_row_the_main_branch_already_has_is_skipped_not_a_crash(): void
    {
        // The local run: a shared "Full City" zone beside Main Branch's own copy.
        $zone = fn (?int $branch, string $name, string $code) => DB::table('delivery_zones')->insertGetId([
            'tenant_id' => $this->tenant->id, 'branch_id' => $branch, 'name' => $name, 'code' => $code,
        ]);
        $zone($this->main->id, 'Full City', 'FULLCITY');
        $duplicate = $zone(null, 'Full City', 'FULLCITY');
        $unique = $zone(null, 'Old Town', 'OLDTOWN');

        $this->artisan('branch:backfill')
            ->expectsOutputToContain('Not filled - the main branch already has one')
            ->assertSuccessful();

        // The duplicate is left for a person to merge; the rest is filled.
        $this->assertNull($this->branchOf('delivery_zones', $duplicate));
        $this->assertSame($this->main->id, $this->branchOf('delivery_zones', $unique));
    }

    public function test_shared_rows_get_the_main_branch_too_unless_kept_shared(): void
    {
        [$order, $customer] = $this->legacyRows();
        Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'Second', 'code' => 'SECOND', 'is_active' => true]);

        // --keep-shared leaves a shared customer visible to both branches.
        $this->artisan('branch:backfill', ['--keep-shared' => true])->assertSuccessful();
        $this->assertSame($this->main->id, $this->branchOf('orders', $order));
        $this->assertNull($this->branchOf('customers', $customer));

        // By default shared records get the main branch as well.
        $this->artisan('branch:backfill')->assertSuccessful();
        $this->assertSame($this->main->id, $this->branchOf('customers', $customer));
    }
}
