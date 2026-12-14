<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\LoyaltyAccount;
use App\Models\LoyaltyTransaction;
use App\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Loyalty points (req Phase 9): integer points, configurable earn/burn, expiry,
 * and redemption as a discount.
 *
 * The transaction ledger is the truth; `points_balance` on the account is a
 * running total this service alone maintains, so a balance can always be
 * re-derived from the rows if it is ever doubted.
 */
class LoyaltyService
{
    /** How many points an order earns, from its NET (pre-tax) spend. */
    public function pointsFor(Order $order): int
    {
        $per = max(1, (int) config('loyalty.earn_per_paisa', 10000));
        $net = max(0, (int) $order->subtotal - (int) $order->discount_total);

        return intdiv($net, $per);
    }

    public function accountFor(Customer $customer): LoyaltyAccount
    {
        return $customer->loyaltyAccount()->firstOrCreate(
            ['customer_id' => $customer->id],
            ['points_balance' => 0, 'lifetime_points' => 0],
        );
    }

    /**
     * Award points for a completed order. Idempotent per order: a retry (or a
     * second call from a queued listener) never doubles the award.
     */
    public function earn(Order $order, ?Customer $customer = null): ?LoyaltyTransaction
    {
        $customer ??= $order->customer;

        if (! $customer) {
            return null;
        }

        $points = $this->pointsFor($order);

        if ($points <= 0) {
            return null;
        }

        $account = $this->accountFor($customer);

        $already = LoyaltyTransaction::where('loyalty_account_id', $account->id)
            ->where('order_id', $order->id)
            ->where('type', LoyaltyTransaction::TYPE_EARN)
            ->exists();

        if ($already) {
            return null;
        }

        $months = (int) config('loyalty.expiry_months', 12);

        return DB::transaction(function () use ($account, $order, $points, $months) {
            $tx = LoyaltyTransaction::create([
                'loyalty_account_id' => $account->id,
                'order_id' => $order->id,
                'type' => LoyaltyTransaction::TYPE_EARN,
                'points' => $points,
                'expires_at' => $months > 0 ? CarbonImmutable::now()->addMonths($months)->toDateString() : null,
                'note' => 'Order #'.$order->order_number,
            ]);

            $account->update([
                'points_balance' => (int) $account->points_balance + $points,
                'lifetime_points' => (int) $account->lifetime_points + $points,
            ]);

            return $tx;
        });
    }

    /**
     * Redeem points as a discount, returning [points, value in paisa]. The
     * caller applies the value to the order — this service only moves points.
     *
     * @return array{0:int, 1:int}
     */
    public function redeem(Customer $customer, int $points, ?Order $order = null, ?int $userId = null): array
    {
        if ($order && (int) $order->customer_id !== (int) $customer->id) {
            throw new RuntimeException('Loyalty points can only be redeemed on that customer\'s order.');
        }

        $account = $this->accountFor($customer);
        $min = (int) config('loyalty.min_redeem_points', 50);

        if ($points < $min) {
            throw new RuntimeException("At least {$min} points are needed to redeem.");
        }

        if ($points > (int) $account->points_balance) {
            throw new RuntimeException('That is more points than this customer has.');
        }

        $value = $points * (int) config('loyalty.point_value_paisa', 100);

        // Never hand back more than the bill is worth.
        if ($order) {
            $payable = max(0, (int) $order->subtotal - (int) $order->discount_total);
            if ($value > $payable) {
                throw new RuntimeException('That is more than the order is worth.');
            }
        }

        DB::transaction(function () use ($account, $order, $points, $value, $userId) {
            LoyaltyTransaction::create([
                'loyalty_account_id' => $account->id,
                'order_id' => $order?->id,
                'type' => LoyaltyTransaction::TYPE_REDEEM,
                'points' => -$points,
                'value' => $value,
                'note' => $order ? 'Redeemed on order #'.$order->order_number : 'Redeemed',
                'created_by' => $userId,
            ]);

            $account->update(['points_balance' => (int) $account->points_balance - $points]);
        });

        return [$points, $value];
    }

    public function reverseForOrder(Order $order, ?int $userId = null): int
    {
        $rows = LoyaltyTransaction::where('order_id', $order->id)
            ->whereIn('type', [LoyaltyTransaction::TYPE_EARN, LoyaltyTransaction::TYPE_REDEEM])
            ->orderBy('id')
            ->get();

        $net = 0;

        foreach ($rows as $row) {
            $net += DB::transaction(function () use ($row, $order, $userId) {
                $account = LoyaltyAccount::lockForUpdate()->find($row->loyalty_account_id);

                if (! $account || $this->isReversed($row)) {
                    return 0;
                }

                $points = $row->type === LoyaltyTransaction::TYPE_REDEEM
                    ? -(int) $row->points
                    : -min((int) $row->points, (int) $account->points_balance);

                LoyaltyTransaction::create([
                    'tenant_id' => $row->tenant_id,
                    'loyalty_account_id' => $account->id,
                    'order_id' => $order->id,
                    'type' => LoyaltyTransaction::TYPE_REVERSAL,
                    'points' => $points,
                    'value' => $row->type === LoyaltyTransaction::TYPE_REDEEM ? -(int) $row->value : 0,
                    'note' => 'reversed:'.$row->id,
                    'created_by' => $userId,
                ]);

                $account->update([
                    'points_balance' => (int) $account->points_balance + $points,
                    'lifetime_points' => $row->type === LoyaltyTransaction::TYPE_EARN
                        ? max(0, (int) $account->lifetime_points - (int) $row->points)
                        : (int) $account->lifetime_points,
                ]);

                return $points;
            });
        }

        return $net;
    }

    protected function isReversed(LoyaltyTransaction $row): bool
    {
        return LoyaltyTransaction::where('loyalty_account_id', $row->loyalty_account_id)
            ->where('type', LoyaltyTransaction::TYPE_REVERSAL)
            ->where('note', 'reversed:'.$row->id)
            ->exists();
    }

    /** A manual correction by a manager, up or down. */
    public function adjust(Customer $customer, int $points, string $note, ?int $userId = null): LoyaltyTransaction
    {
        $account = $this->accountFor($customer);

        if ($points === 0) {
            throw new RuntimeException('An adjustment must be a non-zero number of points.');
        }

        if ($points < 0 && abs($points) > (int) $account->points_balance) {
            throw new RuntimeException('That would take the balance below zero.');
        }

        return DB::transaction(function () use ($account, $points, $note, $userId) {
            $tx = LoyaltyTransaction::create([
                'loyalty_account_id' => $account->id,
                'type' => LoyaltyTransaction::TYPE_ADJUST,
                'points' => $points,
                'note' => $note,
                'created_by' => $userId,
            ]);

            $account->update([
                'points_balance' => (int) $account->points_balance + $points,
                'lifetime_points' => $points > 0
                    ? (int) $account->lifetime_points + $points
                    : (int) $account->lifetime_points,
            ]);

            return $tx;
        });
    }

    /**
     * Expire points that have aged out. Run daily. Each earn row is expired at
     * most once — its own `expire` row references it in the note — and a
     * balance is never pushed below zero by expiry.
     *
     * @return int points expired
     */
    public function expireDue(?string $asOf = null): int
    {
        $asOf ??= BusinessDayService::today();
        $expired = 0;

        $due = LoyaltyTransaction::where('type', LoyaltyTransaction::TYPE_EARN)
            ->whereNotNull('expires_at')
            ->whereDate('expires_at', '<=', $asOf)
            ->get();

        foreach ($due as $earn) {
            $alreadyExpired = LoyaltyTransaction::where('type', LoyaltyTransaction::TYPE_EXPIRE)
                ->where('loyalty_account_id', $earn->loyalty_account_id)
                ->where('note', 'expired:'.$earn->id)
                ->exists();

            if ($alreadyExpired || $this->isReversed($earn)) {
                continue;
            }

            $account = LoyaltyAccount::find($earn->loyalty_account_id);

            if (! $account) {
                continue;
            }

            // Only what is still there can expire.
            $points = min((int) $earn->points, (int) $account->points_balance);

            if ($points <= 0) {
                continue;
            }

            DB::transaction(function () use ($account, $earn, $points) {
                LoyaltyTransaction::create([
                    'tenant_id' => $earn->tenant_id,
                    'loyalty_account_id' => $account->id,
                    'type' => LoyaltyTransaction::TYPE_EXPIRE,
                    'points' => -$points,
                    'note' => 'expired:'.$earn->id,
                ]);

                $account->update(['points_balance' => (int) $account->points_balance - $points]);
            });

            $expired += $points;
        }

        return $expired;
    }
}
