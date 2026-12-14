<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Fired after an order is fully paid and marked completed (dispatched
 * post-commit by CheckoutService). Carries only scalars so the queued listener
 * re-loads fresh state in the correct tenant context rather than working from a
 * serialized model snapshot.
 */
class OrderCompleted
{
    use Dispatchable;

    public function __construct(
        public string $orderId,
        public int $tenantId,
    ) {
    }
}
