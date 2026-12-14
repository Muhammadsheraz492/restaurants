<?php

namespace Tests\Feature;

use App\Http\Middleware\ApiToastResponse;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * A success toast says what actually happened. It used to be picked by how
 * the path ended, so a purchase order confirm said "Sent to the kitchen" and a
 * single voided line said "Order voided".
 */
class ToastMessagesTest extends TestCase
{
    use RefreshDatabase;

    protected function toastFor(string $method, string $path): string
    {
        $middleware = new ApiToastResponse();

        return (fn () => $this->successMessage(Request::create($path, $method)))->call($middleware);
    }

    public function test_each_action_gets_its_own_message(): void
    {
        $expected = [
            ['POST', '/api/v1/orders/5/confirm', 'Sent to the kitchen.'],
            ['POST', '/api/v1/purchasing/purchase-orders/5/confirm', 'Purchase order confirmed.'],
            ['POST', '/api/v1/purchasing/purchase-returns/5/confirm', 'Purchase return confirmed.'],
            ['POST', '/api/v1/orders/5/void', 'Order voided.'],
            ['POST', '/api/v1/orders/5/items/9/void', 'Item voided.'],
            ['POST', '/api/v1/orders/5/pay', 'Payment completed.'],
            ['POST', '/api/v1/orders/5/splits/2/pay', 'Payment completed.'],
            ['POST', '/api/v1/orders/5/splits/evenly', 'Bill split.'],
            ['POST', '/api/v1/accounting/expenses/5/pay', 'Expense paid.'],
            ['POST', '/api/v1/hr/payroll/5/cancel', 'Payroll run cancelled.'],
            ['POST', '/api/v1/inventory/stock-counts/5/cancel', 'Stock count cancelled.'],
            ['POST', '/api/v1/kitchen/tickets/5/bump', 'Ticket bumped.'],
            ['POST', '/api/v1/register/sessions/5/close', 'Drawer closed.'],
            ['POST', '/api/v1/table-sessions/5/close', 'Table closed.'],
            // Plain saves keep the plain wording.
            ['POST', '/api/v1/catalogue/taxes', 'Saved successfully.'],
            ['PUT', '/api/v1/catalogue/taxes/5', 'Updated successfully.'],
            ['DELETE', '/api/v1/catalogue/taxes/5', 'Deleted successfully.'],
        ];

        foreach ($expected as [$method, $path, $message]) {
            $this->assertSame($message, $this->toastFor($method, $path), "$method $path");
        }
    }

    public function test_a_customer_lookup_only_toasts_when_it_adds_someone(): void
    {
        $tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Toast Restaurant', 'slug' => 'toast-test', 'admin_name' => 'Admin',
            'admin_email' => 'admin@toast.test', 'admin_password' => 'password',
        ]);
        app(TenantContext::class)->set($tenant->id);
        $user = User::where('tenant_id', $tenant->id)->firstOrFail();
        $lookup = fn (array $data) => $this->actingAs($user, 'user')
            ->withHeader('X-Toast', '1')->postJson('/api/v1/customers/lookup', $data)->assertOk();

        // A search that finds nobody, and one that finds someone: no toast.
        $this->assertFalse($lookup(['phone' => '03001234567'])->json('toast'));
        $this->assertSame('Customer added.', $lookup(['phone' => '03001234567', 'create' => true, 'name' => 'Ali'])->json('toast.message'));
        $this->assertFalse($lookup(['phone' => '03001234567'])->json('toast'));
    }
}
