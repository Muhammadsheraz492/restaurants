<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ApiToastResponse
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->is('api/*') || ! $response instanceof JsonResponse) {
            return $response;
        }
        $silent = in_array(strtolower((string) $request->header('X-Toast')), ['0', 'false', 'off'], true);
        $payload = $response->getData(true);
        $status = $response->getStatusCode();
        $successToast = $status >= 200
            && $status < 300
            && ! $silent
            && $this->isMutation($request)
            && $this->supportsSuccessToast($request);

        if (! is_array($payload)) {
            if ($successToast) {
                $response->headers->set('X-Toast-Type', 'success');
                $response->headers->set('X-Toast-Message', $this->successMessage($request));
            }

            return $response;
        }

        // A response may turn its own toast off ('toast' => false) when it
        // turned out to change nothing, e.g. a lookup that only searched.
        if ($successToast && ($payload['toast'] ?? null) !== false) {
            $payload['toast'] ??= [
                'type' => 'success',
                'message' => $payload['message'] ?? $this->successMessage($request),
            ];
            $response->setData($payload);
        } elseif ($status >= 400 && ! isset($payload['toast'])) {
            $message = $this->errorMessage($payload);
            if ($message) {
                $payload['toast'] = [
                    'type' => 'error',
                    'message' => $message,
                ];
                $response->setData($payload);
            }
        }

        return $response;
    }

    protected function isMutation(Request $request): bool
    {
        return in_array(strtoupper($request->method()), ['POST', 'PUT', 'PATCH', 'DELETE'], true);
    }

    protected function supportsSuccessToast(Request $request): bool
    {
        return ! $request->is('api/login')
            && ! $request->is('api/login/remember')
            && ! $request->is('api/forgot-password')
            && ! $request->is('api/reset-password')
            && ! $request->is('api/*/logout')
            && ! $request->is('api/integrations/*')
            && ! $request->is('api/v1/broadcasting/auth')
            && ! $request->is('api/v1/pricing/combos/*/preview');
    }
    protected const MESSAGES = [
        // Till
        'POST api/v1/orders/*/splits/*/pay' => 'Payment completed.',
        'POST api/v1/orders/*/pay' => 'Payment completed.',
        'POST api/v1/orders/*/confirm' => 'Sent to the kitchen.',
        'POST api/v1/orders/*/send-out' => 'Order sent to the rider.',
        'POST api/v1/orders/*/items/*/void' => 'Item voided.',
        'POST api/v1/orders/*/void' => 'Order voided.',
        'POST api/v1/orders/*/discount' => 'Discount applied.',
        'POST api/v1/orders/*/combo' => 'Combo added.',
        'POST api/v1/orders/*/items/*/price-override' => 'Price changed.',
        'POST api/v1/orders/*/splits/*' => 'Bill split.',
        // Tables
        'POST api/v1/table-sessions' => 'Table opened.',
        'POST api/v1/table-sessions/*/close' => 'Table closed.',
        'POST api/v1/table-sessions/*/merge' => 'Tables merged.',
        'POST api/v1/table-sessions/*/transfer-table' => 'Moved to the new table.',
        'POST api/v1/table-sessions/*/transfer-waiter' => 'Waiter changed.',
        // Kitchen
        'POST api/v1/kitchen/tickets/*/start' => 'Ticket started.',
        'POST api/v1/kitchen/tickets/*/bump' => 'Ticket bumped.',
        'POST api/v1/kitchen/tickets/*/recall' => 'Ticket recalled.',
        // Delivery
        'POST api/v1/delivery/runs/*/assign' => 'Rider assigned.',
        'POST api/v1/delivery/runs/*/dispatch' => 'Rider sent out.',
        'POST api/v1/delivery/runs/*/deliver' => 'Delivery marked as delivered.',
        'POST api/v1/delivery/runs/*/fail' => 'Delivery marked as failed.',
        'PUT api/v1/delivery/runs/*/zone' => 'Delivery zone updated.',
        'POST api/v1/delivery/riders/*/settle' => 'Rider cash settled.',
        // Cash drawer
        'POST api/v1/register/sessions' => 'Drawer opened.',
        'POST api/v1/register/sessions/*/verify' => 'Opening float counted — the till is open.',
        'POST api/v1/register/sessions/*/movements' => 'Cash movement recorded.',
        'POST api/v1/register/sessions/*/close' => 'Drawer closed.',
        // Catalogue
        'POST api/v1/catalogue/menu-items/*/duplicate' => 'Menu item duplicated.',
        'PUT api/v1/catalogue/variants/*/recipe' => 'Recipe saved.',
        'PUT api/v1/catalogue/modifiers/*/recipe' => 'Recipe saved.',
        // Customers
        'POST api/v1/customers/*/loyalty/adjust' => 'Points adjusted.',
        'POST api/v1/customers/*/loyalty/redeem' => 'Points redeemed.',
        'POST api/v1/customer-payments' => 'Payment recorded.',
        'POST api/v1/customer-payments/*/reverse' => 'Payment reversed.',
        // Purchasing
        'POST api/v1/purchasing/purchase-orders/*/confirm' => 'Purchase order confirmed.',
        'POST api/v1/purchasing/purchase-orders/*/revert' => 'Purchase order moved back to draft.',
        'POST api/v1/purchasing/purchase-orders/*/cancel' => 'Purchase order cancelled.',
        'POST api/v1/purchasing/purchase-returns/*/confirm' => 'Purchase return confirmed.',
        'POST api/v1/purchasing/goods-receipts' => 'Delivery received.',
        'POST api/v1/purchasing/supplier-payments' => 'Payment recorded.',
        'POST api/v1/purchasing/supplier-payments/*/reverse' => 'Payment reversed.',
        // Inventory
        'POST api/v1/inventory/stock-counts/*/post' => 'Stock count posted.',
        'POST api/v1/inventory/stock-counts/*/cancel' => 'Stock count cancelled.',
        'POST api/v1/inventory/wastages' => 'Wastage recorded.',
        'POST api/v1/inventory/movements' => 'Stock movement recorded.',
        // Accounting
        'POST api/v1/accounting/expenses/*/pay' => 'Expense paid.',
        'POST api/v1/accounting/journal' => 'Journal entry posted.',
        'POST api/v1/accounting/journal/*/reverse' => 'Journal entry reversed.',
        'POST api/v1/accounting/capital/invest' => 'Investment recorded.',
        'POST api/v1/accounting/capital/withdraw' => 'Withdrawal recorded.',
        'POST api/v1/accounting/capital/opening/save' => 'Opening balances saved.',
        'POST api/v1/accounting/capital/opening/finalize' => 'Opening balances finalised.',
        // Staff & payroll
        'POST api/v1/hr/roster' => 'Shift assigned.',
        'POST api/v1/hr/payroll/*/approve' => 'Payroll approved.',
        'POST api/v1/hr/payroll/*/paid' => 'Payroll marked as paid.',
        'POST api/v1/hr/payroll/*/recalculate' => 'Payroll recalculated.',
        'POST api/v1/hr/payroll/*/cancel' => 'Payroll run cancelled.',
        // Settings
        'POST api/v1/settings/appearance/reset-colours' => 'Colours reset to the defaults.',
        'POST api/v1/settings/branches/*/restore' => 'Branch restored.',
        'POST api/v1/settings/users/*/restore' => 'User restored.',
        'POST api/v1/uploads/image' => 'Photo uploaded.',
        // Platform
        'POST api/platform/tenants/*/activate' => 'Tenant activated.',
        'POST api/platform/tenants/*/suspend' => 'Tenant suspended.',
        'POST api/platform/tenants/*/reactivate' => 'Tenant reactivated.',
        'POST api/platform/tenants/*/cancel' => 'Tenant cancelled.',
        'POST api/platform/tenants/*/subscription/end' => 'Subscription ended.',
    ];

    protected function successMessage(Request $request): string
    {
        $method = strtoupper($request->method());
        $path = trim($request->path(), '/');

        foreach (self::MESSAGES as $route => $message) {
            [$verb, $pattern] = explode(' ', $route, 2);
            $regex = '#^'.str_replace('\*', '[^/]+', preg_quote($pattern, '#')).'$#';
            if ($verb === $method && preg_match($regex, $path)) {
                return $message;
            }
        }

        return match ($method) {'DELETE' => 'Deleted successfully.',
            'POST' => 'Saved successfully.',
            default => 'Updated successfully.',
        };
    }

    protected function errorMessage(array $payload): ?string
    {
        $errors = $payload['errors'] ?? null;
        if (is_array($errors)) {
            foreach ($errors as $messages) {
                if (is_array($messages) && isset($messages[0]) && is_string($messages[0])) {
                    return $messages[0];
                }
                if (is_string($messages) && $messages !== '') {
                    return $messages;
                }
            }
        }

        return isset($payload['message']) && is_string($payload['message'])
            ? $payload['message']
            : null;
    }
}
