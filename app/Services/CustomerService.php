<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\LoyaltyAccount;
use App\Models\Order;
use App\Models\Scopes\BranchScope;
use Illuminate\Support\Facades\DB;

/**
 * Customers, keyed by phone (req Phase 9). The till types a number and expects
 * the person, their addresses and their history back in one hop.
 */
class CustomerService
{
    public function normalisePhone(string $phone): string
    {
        $digits = preg_replace('/[^0-9+]/', '', trim($phone)) ?: $phone;

        return preg_replace('/^(?:\+92|0092)(?=\d{9,10}$)/', '0', $digits);
    }

    /** Find by phone, or create the customer on the spot. */
    public function findOrCreateByPhone(string $phone, array $attributes = []): Customer
    {
        $phone = $this->normalisePhone($phone);
        $branchId = $attributes['branch_id']
            ?? request()->attributes->get('branch_id')
            ?? auth()->user()?->current_branch_id
            ?? auth()->user()?->branch_id;

        $customer = Customer::withoutGlobalScope(BranchScope::class)
            ->where('phone', $phone)
            ->first();

        if ($customer) {
            // A name typed at the till fills in a blank we already have.
            if (! empty($attributes['name']) && blank($customer->name)) {
                $customer->update(['name' => $attributes['name']]);
            }

            if ($branchId) {
                $customer->branches()->syncWithoutDetaching([(int) $branchId]);
                if (! $customer->branch_id) {
                    $customer->forceFill(['branch_id' => (int) $branchId])->save();
                }
            }

            return $customer->fresh(['branches']);
        }

        return app(DocumentNumberService::class)->locked(Customer::class, fn () => DB::transaction(function () use ($phone, $attributes, $branchId) {
            $customer = Customer::create([
                'branch_id' => $branchId,
                'code' => Customer::nextCode(),
                'phone' => $phone,
                'name' => $attributes['name'] ?? null,
                'email' => $attributes['email'] ?? null,
                'notes' => $attributes['notes'] ?? null,
                'is_active' => true,
            ]);

            if ($branchId) {
                $customer->branches()->sync([(int) $branchId]);
            }

            // Every customer gets a wallet immediately, so points can be earned
            // on their very first order without a special case.
            LoyaltyAccount::create([
                'customer_id' => $customer->id,
                'points_balance' => 0,
                'lifetime_points' => 0,
            ]);

            return $customer;
        }));
    }

    /**
     * Roll the customer's denormalised history forward. Called once per
     * completed order, so orders_count is a true count of completed sales.
     */
    public function recordOrder(Customer $customer, Order $order): void
    {
        $customer->update([
            'orders_count' => (int) $customer->orders_count + 1,
            'total_spend' => (int) $customer->total_spend + (int) $order->total,
            'first_order_at' => $customer->first_order_at ?? ($order->completed_at ?? now()),
            'last_order_at' => $order->completed_at ?? now(),
        ]);
    }

    /** Recent orders for the till's history panel. */
    public function history(Customer $customer, int $limit = 20)
    {
        return $customer->orders()
            ->latest('created_at')
            ->limit($limit)
            ->get();
    }
}
