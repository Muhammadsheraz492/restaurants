<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\Order;
use App\Support\TenantContext;
use Illuminate\Support\Facades\Cache;

/**
 * Per-tenant sequential numbers for orders and invoices. Both queries run
 * inside the tenant global scope, so the sequences are isolated per tenant.
 */
class OrderNumberService
{
    public const ORDER = 'order';

    public const INVOICE = 'invoice';

    public function __construct(protected TenantContext $tenant)
    {
    }
    public function locked(string $kind, callable $callback): mixed
    {
        $tenantId = $this->tenant->id() ?? 'none';

        return Cache::lock("{$kind}-number:{$tenantId}", 15)->block(5, $callback);
    }

    public function nextOrderNumber(): int
    {
        $max = (int) Order::max('order_number');

        return max($max + 1, 1001);
    }

    public function nextInvoiceNumber(): string
    {
        $prefix = (string) config('pos.invoice_prefix', 'INV-');
        $pad = (int) config('pos.invoice_pad', 6);

        // Highest numeric suffix used so far for this tenant.
        $last = Invoice::query()
            ->orderByDesc('id')
            ->value('invoice_number');

        $seq = 0;
        if ($last && preg_match('/(\d+)\s*$/', $last, $m)) {
            $seq = (int) $m[1];
        }

        return $prefix.str_pad((string) ($seq + 1), $pad, '0', STR_PAD_LEFT);
    }
}