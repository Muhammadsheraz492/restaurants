<?php

namespace Tests\Feature;

use App\Models\JournalEntry;
use App\Models\Order;
use App\Models\RegisterSession;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Branch;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * GEN-001: between midnight and 05:00 in Pakistan the UTC date is still
 * yesterday. The restaurant's "today" — for stamping dates and for filtering
 * by date — is the Pakistan date.
 */
class PakistanDateTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Date Restaurant',
            'slug' => 'date-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@date.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);
        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();

        // 29 September, 00:30 in Pakistan = 28 September, 19:30 UTC.
        Carbon::setTestNow(Carbon::parse('2026-09-28 19:30:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_times_are_stored_in_utc_but_shown_in_the_restaurants_timezone(): void
    {
        RegisterSession::create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => Branch::where('tenant_id', $this->tenant->id)->firstOrFail()->id,
            'cashier_id' => $this->user->id, 'opened_by' => $this->user->id,
            'business_date' => '2026-09-29', 'status' => RegisterSession::STATUS_OPEN,
            'opening_float' => 0, 'opened_at' => now(),
        ]);
        $id = $this->actingAs($this->user, 'user')
            ->postJson('/api/v1/orders', ['order_type' => 'takeaway'])
            ->assertCreated()->json('data.id');

        // Paid at 10:31 UTC = 15:31 in Pakistan.
        Order::whereKey($id)->update(['status' => Order::STATUS_COMPLETED, 'completed_at' => Carbon::parse('2026-09-29 10:31:47', 'UTC')]);

        // The database keeps UTC...
        $this->assertSame('2026-09-29 10:31:47', Order::findOrFail($id)->completed_at->utc()->toDateTimeString());

        // ...the screens get Pakistan time.
        $this->actingAs($this->user, 'user')->getJson("/api/v1/orders/{$id}")
            ->assertOk()->assertJsonPath('data.completed_at', '2026-09-29 15:31:47');
    }

    public function test_one_setting_decides_the_timezone_for_a_server_in_another_country(): void
    {
        // A server abroad sets APP_BUSINESS_TIMEZONE=Asia/Dubai (UTC+4).
        config(['app.business_timezone' => 'Asia/Dubai']);

        $tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Dubai Restaurant',
            'slug' => 'dubai-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@dubai.test',
            'admin_password' => 'password',
        ]);
        app(TenantContext::class)->set($tenant->id);

        // 19:30 UTC is 23:30 in Dubai: still the 28th there.
        $this->assertSame('2026-09-28', \App\Services\BusinessDayService::today());

        // The screens are told the same zone.
        $admin = User::where('tenant_id', $tenant->id)->firstOrFail();
        $this->actingAs($admin, 'user')->getJson('/api/v1/me')
            ->assertOk()->assertJsonPath('tenant.timezone', 'Asia/Dubai');
    }

    public function test_a_reversal_after_midnight_is_dated_today_in_pakistan(): void
    {
        $reference = $this->actingAs($this->user, 'user')->postJson('/api/v1/accounting/journal', [
            'business_date' => '2026-09-29',
            'rows' => [
                ['account_code' => '6350', 'debit' => 10_000],
                ['account_code' => '1110', 'credit' => 10_000],
            ],
        ])->assertCreated()->json('data.reference');

        $mirror = $this->actingAs($this->user, 'user')
            ->postJson("/api/v1/accounting/journal/{$reference}/reverse")
            ->assertCreated()->json('data.reference');

        $this->assertSame('2026-09-29', JournalEntry::where('reference', $mirror)->firstOrFail()->business_date->toDateString());
    }

    public function test_an_order_rung_up_after_midnight_is_found_under_todays_date(): void
    {
        RegisterSession::create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => Branch::where('tenant_id', $this->tenant->id)->firstOrFail()->id,
            'cashier_id' => $this->user->id, 'opened_by' => $this->user->id,
            'business_date' => '2026-09-29', 'status' => RegisterSession::STATUS_OPEN,
            'opening_float' => 0, 'opened_at' => now(),
        ]);

        $id = $this->actingAs($this->user, 'user')
            ->postJson('/api/v1/orders', ['order_type' => 'takeaway'])
            ->assertCreated()->json('data.id');
        Order::whereKey($id)->update(['status' => Order::STATUS_COMPLETED, 'completed_at' => now()]);

        $ids = collect($this->actingAs($this->user, 'user')
            ->getJson('/api/v1/orders?from=2026-09-29&to=2026-09-29')
            ->assertOk()->json('data'))->pluck('id')->all();

        $this->assertContains($id, $ids);
    }
}
