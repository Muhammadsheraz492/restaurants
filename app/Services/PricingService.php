<?php

namespace App\Services;

use App\Models\MenuItemVariant;
use App\Models\Order;
use App\Models\PriceRule;
use App\Models\PriceRuleCondition;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Evaluates price rules (req Phase 8).
 *
 * Two things matter about WHEN a rule fires. Date-based conditions are tested
 * against the BUSINESS DATE — so a rule for "Tuesday" still applies to a sale
 * rung at 01:00 on Wednesday if the trading day started Tuesday 06:00 — while
 * a time window is tested against the WALL CLOCK, because "happy hour 3-6pm"
 * means the clock on the wall. A Ramadan override is just a rule carrying a
 * date_range condition and its own window at a higher priority.
 *
 * The winning price is snapshotted onto the order line at line-add, so a bill
 * never shifts under the guest when happy hour ends mid-meal.
 */
class PricingService
{
    public function __construct(protected BusinessDayService $businessDays)
    {
    }

    /**
     * Build the context a rule is judged against.
     *
     * @return array{business_date: CarbonImmutable, at: CarbonImmutable, order_type: string, subtotal: int}
     */
    public function context(Order $order, ?CarbonImmutable $at = null): array
    {
        $at ??= CarbonImmutable::now();

        return [
            'business_date' => $this->businessDays->businessDateFor($order->tenant_id, $order->branch_id, $at),
            'at' => $at,
            'order_type' => (string) $order->order_type,
            'subtotal' => (int) $order->subtotal,
        ];
    }

    /**
     * The best price for one variant right now.
     *
     * @return array{0:int, 1:PriceRule|null} [unit price in paisa, the rule that set it]
     */
    public function priceForVariant(MenuItemVariant $variant, array $context): array
    {
        $base = $variant->price->paisa;
        $applied = null;
        $price = $base;

        foreach ($this->rulesFor(PriceRule::SCOPE_ITEM, $context) as $rule) {
            if (! $this->targets($rule, $variant)) {
                continue;
            }

            $candidate = $rule->applyTo($price);

            // A rule only ever helps the guest; one that would raise the price
            // is ignored rather than silently overcharging.
            if ($candidate >= $price) {
                continue;
            }

            $price = $candidate;
            $applied = $rule;

            // A non-stackable rule is the final word.
            if (! $rule->stackable) {
                break;
            }
        }

        return [$price, $applied];
    }

    /**
     * The best whole-order discount right now, in paisa.
     *
     * @return array{0:int, 1:PriceRule|null}
     */
    public function orderDiscount(Order $order, ?array $context = null): array
    {
        $context ??= $this->context($order);
        $subtotal = (int) $order->subtotal;

        if ($subtotal <= 0) {
            return [0, null];
        }

        $discount = 0;
        $applied = null;

        foreach ($this->rulesFor(PriceRule::SCOPE_ORDER, $context) as $rule) {
            $remaining = $subtotal - $discount;
            $candidate = $remaining - $rule->applyTo($remaining);

            if ($candidate <= 0) {
                continue;
            }

            $discount += $candidate;
            $applied = $rule;

            if (! $rule->stackable) {
                break;
            }
        }

        return [min($discount, $subtotal), $applied];
    }

    /**
     * Active rules of a scope whose conditions all pass, cheapest priority
     * first. Loaded per call — the rule set is small and must reflect edits
     * immediately.
     *
     * @return Collection<int, PriceRule>
     */
    public function rulesFor(string $scope, array $context): Collection
    {
        return PriceRule::with('conditions')
            ->where('is_active', true)
            ->where('scope', $scope)
            ->orderBy('priority')
            ->orderBy('id')
            ->get()
            ->filter(fn (PriceRule $rule) => $this->matches($rule, $context))
            ->values();
    }

    /** Does this rule target the given variant? A rule with no target hits everything. */
    protected function targets(PriceRule $rule, MenuItemVariant $variant): bool
    {
        return match ($rule->target_type) {
            PriceRule::TARGET_MENU_ITEM => (int) $rule->target_id === (int) $variant->menu_item_id,
            PriceRule::TARGET_CATEGORY => (int) $rule->target_id === (int) $variant->menuItem?->category_id,
            default => true,
        };
    }

    /** Every condition must pass. A rule with no conditions always applies. */
    public function matches(PriceRule $rule, array $context): bool
    {
        foreach ($rule->conditions as $condition) {
            if (! $this->conditionPasses($condition, $context)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Each of a rule's conditions and whether it holds right now.
     *
     * "Why is my happy hour not showing?" is answered by the condition that
     * failed, not by the rule's absence from a list.
     *
     * @return array<int, array{type: string, payload: mixed, passes: bool}>
     */
    public function explain(PriceRule $rule, array $context): array
    {
        return $rule->conditions->map(fn (PriceRuleCondition $c) => [
            'type' => $c->type,
            'payload' => $c->payload,
            'passes' => $this->conditionPasses($c, $context),
        ])->values()->all();
    }

    protected function conditionPasses(PriceRuleCondition $condition, array $context): bool
    {
        $payload = (array) $condition->payload;
        /** @var CarbonImmutable $businessDate */
        $businessDate = $context['business_date'];
        /** @var CarbonImmutable $at */
        $at = $context['at'];

        return match ($condition->type) {
            // ISO day numbers (1 = Monday), read from the BUSINESS date so a
            // late-night sale still counts as the trading day it belongs to.
            PriceRuleCondition::TYPE_DAY_OF_WEEK => in_array(
                (int) $businessDate->isoWeekday(),
                array_map('intval', $payload['days'] ?? []),
                true
            ),

            // Wall-clock window. A window that wraps midnight (22:00–02:00) is
            // treated as spanning the boundary rather than as an empty range.
            PriceRuleCondition::TYPE_TIME_WINDOW => $this->withinTimeWindow(
                $at->format('H:i'),
                (string) ($payload['from'] ?? '00:00'),
                (string) ($payload['to'] ?? '23:59')
            ),

            // Calendar override (Ramadan, a festival week) against business date.
            PriceRuleCondition::TYPE_DATE_RANGE => $this->withinDateRange(
                $businessDate->toDateString(),
                $payload['from'] ?? null,
                $payload['to'] ?? null
            ),

            PriceRuleCondition::TYPE_ORDER_TYPE => in_array(
                $context['order_type'],
                (array) ($payload['types'] ?? []),
                true
            ),

            PriceRuleCondition::TYPE_MIN_SPEND => (int) $context['subtotal'] >= (int) ($payload['amount'] ?? 0),

            default => true,
        };
    }

    protected function withinTimeWindow(string $now, string $from, string $to): bool
    {
        if ($from === $to) {
            return true;
        }

        // Normal window: 15:00–18:00.
        if ($from < $to) {
            return $now >= $from && $now <= $to;
        }

        // Wraps midnight: 22:00–02:00 means late evening OR early morning.
        return $now >= $from || $now <= $to;
    }

    protected function withinDateRange(string $date, ?string $from, ?string $to): bool
    {
        if ($from !== null && $date < $from) {
            return false;
        }

        return ! ($to !== null && $date > $to);
    }
}
