<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Order;
use App\Models\Tenant;
use App\Models\User;
use App\Services\BusinessDayService;
use App\Services\ReceiptRenderer;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TimezoneTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected User $user;
    protected Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Timezone Test Restaurant',
            'slug' => 'timezone-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@timezone.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);
        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
        $this->branch = Branch::where('tenant_id', $this->tenant->id)->firstOrFail();
    }

    public function test_business_date_uses_the_tenant_timezone(): void
    {
        $utc = CarbonImmutable::parse('2026-09-23 19:30:00', 'UTC');

        $date = app(BusinessDayService::class)->businessDateFor(
            $this->tenant->id,
            $this->branch->id,
            $utc,
        );

        // 19:30 UTC is 00:30 on the next day in Pakistan.
        $this->assertSame('Asia/Karachi', app(BusinessDayService::class)->timezoneFor($this->tenant->id));
        $this->assertSame('2026-09-24', $date->toDateString());
    }

    public function test_receipt_displays_stored_utc_time_in_the_tenant_timezone(): void
    {
        $order = Order::create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->branch->id,
            'order_number' => 1001,
            'order_type' => Order::TYPE_TAKEAWAY,
            'status' => Order::STATUS_COMPLETED,
            'subtotal' => 10000,
            'total' => 10000,
            'completed_at' => '2026-09-23 13:35:35',
        ]);

        $receipt = app(ReceiptRenderer::class)->forOrder($order);

        // The database value is UTC; the receipt is what the restaurant reads.
        $this->assertSame('2026-09-23 18:35:35', $receipt['meta']['datetime']);

        // And it prints in 12-hour time, as the kitchen slip does.
        $date = collect(app(\App\Services\Printing\ReceiptLayout::class)->build($receipt))
            ->first(fn ($d) => ($d['kind'] ?? null) === 'row' && ($d['left'] ?? null) === 'Date');
        $this->assertSame('2026-09-23 06:35 PM', $date['right'] ?? null);
    }

    public function test_timezone_setting_can_be_changed_without_changing_storage_convention(): void
    {
        $businessDays = app(BusinessDayService::class);
        $businessDays->saveTimezone($this->tenant->id, 'UTC');

        $this->assertSame('UTC', $businessDays->timezoneFor($this->tenant->id));
        $this->assertSame(
            '2026-09-23',
            $businessDays->businessDateFor(
                $this->tenant->id,
                $this->branch->id,
                CarbonImmutable::parse('2026-09-23 19:30:00', 'UTC'),
            )->toDateString(),
        );
    }
}
