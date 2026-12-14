<?php

namespace App\Http\Controllers\Api\V1\Pricing;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PriceRule;
use App\Models\PriceRuleCondition;
use App\Services\PricingService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Price rules and their conditions (req Phase 8). A rule's conditions are
 * replaced wholesale on save — they are a small AND-list, and editing them
 * piecemeal would leave a half-applied deal live in the meantime.
 */
class PriceRuleController extends Controller
{
    public function __construct(protected PricingService $pricing)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $rules = PriceRule::with('conditions')->orderBy('priority')->orderBy('name')->get();
        $usage = $this->usageByRule();

        // Which of them would fire at this moment, for a plain dine-in order —
        // the same question the "What's live now" dialog asks in detail.
        $firing = $this->firingNow();

        $visible = $rules;

        if ($scope = $request->query('scope')) {
            $visible = $visible->where('scope', $scope)->values();
        }
        if ($request->boolean('active_only')) {
            $visible = $visible->where('is_active', true)->values();
        }
        if ($request->filled('is_active')) {
            $visible = $visible->where('is_active', $request->boolean('is_active'))->values();
        }
        if ($q = trim((string) $request->query('q'))) {
            $needle = mb_strtolower($q);
            $visible = $visible->filter(fn (PriceRule $r) => str_contains(
                mb_strtolower($r->name.' '.$r->code.' '.$r->description),
                $needle,
            ))->values();
        }

        return response()->json([
            'data' => $visible->map(fn (PriceRule $r) => array_merge(
                $this->payload($r),
                ['usage' => $this->usageFor($usage, $r->id)],
                ['firing_now' => $firing->contains($r->id)],
            ))->values(),
            'meta' => [
                'condition_types' => PriceRuleCondition::types(),
                'discount_types' => PriceRule::discountTypes(),
                // Counted over EVERY rule, not the filtered list.
                'kpis' => [
                    'total' => $rules->count(),
                    'live' => $rules->where('is_active', true)->count(),
                    'firing_now' => $firing->count(),
                    // Rules that have actually priced something, and what they
                    // have given away over their whole life.
                    'used' => $usage->count(),
                    'given_away' => (int) $usage->sum('giveaway'),
                ],
            ],
        ]);
    }

    /**
     * One rule in full: what it does, when, and what it has cost so far.
     */
    public function show(PriceRule $priceRule): JsonResponse
    {
        $usage = $this->usageFor($this->usageByRule($priceRule->id), $priceRule->id);

        // An order-scope rule leaves its mark on the ORDER, an item-scope rule
        // on the LINES it repriced — each asks the table it wrote to.
        $orders = $priceRule->scope === PriceRule::SCOPE_ORDER
            ? $this->recentOrderBills($priceRule)
            : $this->recentRuledLines($priceRule);

        return response()->json([
            'data' => array_merge($this->payload($priceRule), [
                'usage' => $usage,
                'recent_orders' => $orders,
            ]),
        ]);
    }

    /** The last 20 orders whose whole BILL an order-scope rule discounted. */
    protected function recentOrderBills(PriceRule $priceRule)
    {
        return Order::where('price_rule_id', $priceRule->id)
            ->with(['items' => fn ($q) => $q->where('is_voided', false)])
            ->latest('id')
            ->limit(20)
            ->get()
            ->map(function (Order $order) {
                $items = $order->items;

                return [
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'order_type' => $order->order_type,
                    'status' => $order->status,
                    'completed_at' => optional($order->completed_at)->toIso8601String(),
                    'lines' => $items->count(),
                    'quantity' => (int) $items->sum('quantity'),
                    // What the guest was charged, pre-tax, once the deal came off.
                    'revenue' => (int) $order->subtotal - (int) $order->discount_total,
                    // The whole-bill discount IS the giveaway of an order deal.
                    'giveaway' => (int) $order->discount_total,
                ];
            })
            ->values()
            ->sortByDesc('completed_at')
            ->values();
    }

    /** The last 20 orders holding a line an item-scope rule repriced. */
    protected function recentRuledLines(PriceRule $priceRule)
    {
        $lines = OrderItem::where('price_rule_id', $priceRule->id)
            ->where('is_voided', false)
            ->with('order')
            ->latest('id')
            ->limit(20)
            ->get()
            ->filter(fn (OrderItem $i) => $i->order !== null);

        return $lines->groupBy('order_id')->map(function ($group) {
            /** @var OrderItem $first */
            $first = $group->first();

            return [
                'order_id' => $first->order_id,
                'order_number' => $first->order->order_number,
                'order_type' => $first->order->order_type,
                'status' => $first->order->status,
                'completed_at' => optional($first->order->completed_at)->toIso8601String(),
                'lines' => $group->count(),
                'quantity' => (int) $group->sum('quantity'),
                'revenue' => (int) $group->sum('line_total'),
                'giveaway' => (int) $group->sum(fn (OrderItem $i) => $i->giveaway()),
            ];
        })->values()->sortByDesc('completed_at')->values();
    }

    /**
     * What each rule has priced, over completed sales.
     *
     * An item rule lowers the price of the lines it matches, so its usage is
     * read off the order_items carrying its id. An order rule discounts the
     * whole bill and never touches a line, so its usage is read off the orders
     * that recorded it (price_rule_id) — the giveaway there is the order's
     * discount_total. A rule only ever appears on one side, so the two maps
     * never collide.
     *
     * @return \Illuminate\Support\Collection<int, array<string, mixed>>
     */
    protected function usageByRule(?int $ruleId = null)
    {
        return $this->itemRuleUsage($ruleId)->union($this->orderRuleUsage($ruleId));
    }

    /** Usage of rules that repriced LINES (item scope), read off the items. */
    protected function itemRuleUsage(?int $ruleId = null)
    {
        $query = OrderItem::whereNotNull('price_rule_id')
            ->where('is_voided', false)
            ->whereHas('order', fn ($q) => $q->where('status', Order::STATUS_COMPLETED));

        if ($ruleId !== null) {
            $query->where('price_rule_id', $ruleId);
        }

        return $query->get()->groupBy('price_rule_id')->map(fn ($group) => [
            'orders' => $group->pluck('order_id')->unique()->count(),
            'lines' => $group->count(),
            'quantity' => (int) $group->sum('quantity'),
            'revenue' => (int) $group->sum('line_total'),
            'giveaway' => (int) $group->sum(fn (OrderItem $i) => $i->giveaway()),
            'last_used_at' => optional($group->max('created_at'))->toIso8601String(),
        ]);
    }

    /** Usage of rules that discounted whole ORDERS, read off the orders. */
    protected function orderRuleUsage(?int $ruleId = null)
    {
        $query = Order::where('status', Order::STATUS_COMPLETED)
            ->whereNotNull('price_rule_id')
            ->with(['items' => fn ($q) => $q->where('is_voided', false)]);

        if ($ruleId !== null) {
            $query->where('price_rule_id', $ruleId);
        }

        return $query->get()->groupBy('price_rule_id')->map(function ($orders) {
            $items = $orders->flatMap(fn (Order $order) => $order->items);

            return [
                'orders' => $orders->count(),
                'lines' => $items->count(),
                'quantity' => (int) $items->sum('quantity'),
                // What those bills fetched: full subtotal less the deal.
                'revenue' => (int) $orders->sum(fn (Order $order) => (int) $order->subtotal - (int) $order->discount_total),
                // What the deal cost: the whole-bill discount it wrote.
                'giveaway' => (int) $orders->sum('discount_total'),
                'last_used_at' => optional($orders->max('completed_at'))->toIso8601String(),
            ];
        });
    }

    /** A rule that has never priced anything still reports a full set of zeroes. */
    protected function usageFor($usage, int $ruleId): array
    {
        return $usage[$ruleId] ?? [
            'orders' => 0,
            'lines' => 0,
            'quantity' => 0,
            'revenue' => 0,
            'giveaway' => 0,
            'last_used_at' => null,
        ];
    }

    /** The ids of the rules firing at this moment, for a plain dine-in order. */
    protected function firingNow()
    {
        $context = $this->contextFrom(request());

        return $this->pricing->rulesFor(PriceRule::SCOPE_ITEM, $context)
            ->merge($this->pricing->rulesFor(PriceRule::SCOPE_ORDER, $context))
            ->pluck('id');
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);

        $rule = DB::transaction(function () use ($data) {
            $rule = PriceRule::create($this->attributes($data));
            $this->syncConditions($rule, $data['conditions'] ?? []);

            return $rule;
        });

        return response()->json(['data' => $this->payload($rule->fresh('conditions'))], 201);
    }

    public function update(Request $request, PriceRule $priceRule): JsonResponse
    {
        $data = $this->validated($request, $priceRule);

        DB::transaction(function () use ($priceRule, $data) {
            $priceRule->update($this->attributes($data));

            if (array_key_exists('conditions', $data)) {
                $this->syncConditions($priceRule, $data['conditions']);
            }
        });

        return response()->json(['data' => $this->payload($priceRule->fresh('conditions'))]);
    }

    public function destroy(PriceRule $priceRule): JsonResponse
    {
        // Sold lines point at the rule that priced them, so retire rather than
        // delete once it has been used — the audit trail must survive.
        if (DB::table('order_items')->where('price_rule_id', $priceRule->id)->exists()) {
            $priceRule->update(['is_active' => false]);

            // Said plainly, so the screen reports a retirement rather than
            // looking like a delete that failed.
            return response()->json([
                'message' => 'Retired — this rule priced past sales, so it has been switched off and kept for the records.',
                'retired' => true,
            ]);
        }

        $priceRule->delete();

        return response()->json(['message' => 'Price rule deleted.', 'retired' => false]);
    }

    /**
     * Which rules would fire right now — a dry run so the manager can see the
     * deal is live before a guest does.
     */
    public function preview(Request $request): JsonResponse
    {
        $context = $this->contextFrom($request);

        // EVERY active rule, not only the ones that fire: "why is my happy hour
        // not showing?" is the question this screen is really asked, and the
        // answer is the condition that failed.
        $rules = PriceRule::with('conditions')
            ->where('is_active', true)
            ->orderBy('priority')
            ->orderBy('id')
            ->get()
            ->map(fn (PriceRule $r) => [
                'id' => $r->id,
                'name' => $r->name,
                'scope' => $r->scope,
                'discount_type' => $r->discount_type,
                'discount_value' => (float) $r->discount_value,
                'priority' => (int) $r->priority,
                'stackable' => (bool) $r->stackable,
                'fires' => $this->pricing->matches($r, $context),
                'conditions' => $this->pricing->explain($r, $context),
            ]);

        return response()->json([
            'data' => [
                'item' => $rules->where('scope', PriceRule::SCOPE_ITEM)->values(),
                'order' => $rules->where('scope', PriceRule::SCOPE_ORDER)->values(),
            ],
            'meta' => [
                'business_date' => $context['business_date']->toDateString(),
                'at' => $context['at']->toDateTimeString(),
                'order_type' => $context['order_type'],
                'subtotal' => $context['subtotal'],
                'firing' => $rules->where('fires', true)->count(),
                'inactive' => PriceRule::where('is_active', false)->count(),
            ],
        ]);
    }

    /** The moment and order a rule is being judged against. */
    protected function contextFrom(Request $request): array
    {
        $at = CarbonImmutable::parse($request->query('at', now()->toDateTimeString()));

        return [
            'business_date' => CarbonImmutable::parse($request->query('business_date', $at->toDateString())),
            'at' => $at,
            'order_type' => (string) $request->query('order_type', 'dine_in'),
            'subtotal' => (int) $request->query('subtotal', 0),
        ];
    }
    protected function validateConditions(array $conditions): void
    {
        $rules = [
            PriceRuleCondition::TYPE_DAY_OF_WEEK => [
                'days' => ['required', 'array', 'min:1'],
                'days.*' => ['integer', 'between:1,7', 'distinct'],
            ],
            PriceRuleCondition::TYPE_TIME_WINDOW => [
                'from' => ['required', 'date_format:H:i'],
                'to' => ['required', 'date_format:H:i', 'different:from'],
            ],
            PriceRuleCondition::TYPE_DATE_RANGE => [
                'from' => ['nullable', 'date', 'required_without:to'],
                'to' => ['nullable', 'date', 'required_without:from', 'after_or_equal:from'],
            ],
            PriceRuleCondition::TYPE_ORDER_TYPE => [
                'types' => ['required', 'array', 'min:1'],
                'types.*' => [Rule::in([Order::TYPE_DINE_IN, Order::TYPE_TAKEAWAY, Order::TYPE_DELIVERY, Order::TYPE_SELF_ORDER, Order::TYPE_AGGREGATOR])],
            ],
            PriceRuleCondition::TYPE_MIN_SPEND => [
                'amount' => ['required', 'integer', 'min:1'],
            ],
        ];

        $messages = [
            'to.after_or_equal' => 'The date range ends before it starts.',
            'to.different' => 'The time window starts and ends at the same time.',
            'from.date_format' => 'Enter the start time as HH:MM (00:00–23:59).',
            'to.date_format' => 'Enter the end time as HH:MM (00:00–23:59).',
            'days.*.between' => 'Days of the week run from 1 (Monday) to 7 (Sunday).',
        ];

        $errors = [];
        foreach ($conditions as $i => $condition) {
            $check = Validator::make($condition['payload'] ?? [], $rules[$condition['type']] ?? [], $messages);

            foreach ($check->errors()->messages() as $field => $fieldErrors) {
                $errors["conditions.{$i}.payload.{$field}"] = $fieldErrors;
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    protected function validated(Request $request, ?PriceRule $rule = null): array
    {
        $tenantId = $request->user()->tenant_id;

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255',
                Rule::unique('price_rules', 'name')->where('tenant_id', $tenantId)->ignore($rule?->id)],
            'code' => ['nullable', 'string', 'max:50'],
            'description' => ['nullable', 'string', 'max:255'],
            'scope' => ['required', Rule::in([PriceRule::SCOPE_ITEM, PriceRule::SCOPE_ORDER])],
            'target_type' => ['nullable', Rule::in([PriceRule::TARGET_CATEGORY, PriceRule::TARGET_MENU_ITEM])],
            // "Limit to a category / an item" is only a limit once it names a
            // real one; without it the rule fires with nothing to say what on.
            'target_id' => array_filter([
                'nullable', 'integer', 'required_with:target_type',
                match ($request->input('target_type')) {
                    PriceRule::TARGET_CATEGORY => Rule::exists('categories', 'id')->where('tenant_id', $tenantId),
                    PriceRule::TARGET_MENU_ITEM => Rule::exists('menu_items', 'id')->where('tenant_id', $tenantId),
                    default => null,
                },
            ]),
            'discount_type' => ['required', Rule::in(PriceRule::discountTypes())],
            'discount_value' => array_merge(
                // A rule that takes nothing off is not a discount.
                ['required', 'numeric', 'gt:0'],
                $request->input('discount_type') === PriceRule::TYPE_PERCENT ? ['max:100'] : [],
            ),
            'priority' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'stackable' => ['boolean'],
            'is_active' => ['boolean'],
            'conditions' => ['sometimes', 'array'],
            'conditions.*.type' => ['required', Rule::in(PriceRuleCondition::types())],
            'conditions.*.payload' => ['required', 'array'],
        ], [
            'name.unique' => 'A price rule with this name already exists (it may be switched off). Edit that one instead.',
            'discount_value.max' => 'A percentage discount cannot be more than 100%.',
            'discount_value.gt' => 'The discount must be more than 0.',
            'target_id.required_with' => $request->input('target_type') === PriceRule::TARGET_MENU_ITEM ? 'Pick the menu item this rule is for.' : 'Pick the category this rule is for.',
            'target_id.exists' => $request->input('target_type') === PriceRule::TARGET_MENU_ITEM ? 'That menu item does not exist.' : 'That category does not exist.',
        ]);

        $this->validateConditions($data['conditions'] ?? []);

        return $data;
    }

    protected function attributes(array $data): array
    {
        return collect($data)->except('conditions')->all();
    }

    protected function syncConditions(PriceRule $rule, array $conditions): void
    {
        $rule->conditions()->delete();

        foreach ($conditions as $condition) {
            $rule->conditions()->create([
                'tenant_id' => $rule->tenant_id,
                'type' => $condition['type'],
                'payload' => $condition['payload'],
            ]);
        }
    }

    protected function payload(PriceRule $r): array
    {
        return [
            'id' => $r->id,
            'name' => $r->name,
            'code' => $r->code,
            'description' => $r->description,
            'scope' => $r->scope,
            'target_type' => $r->target_type,
            'target_id' => $r->target_id,
            'discount_type' => $r->discount_type,
            'discount_value' => (float) $r->discount_value,
            'priority' => (int) $r->priority,
            'stackable' => (bool) $r->stackable,
            'is_active' => (bool) $r->is_active,
            'conditions' => $r->conditions->map(fn (PriceRuleCondition $c) => [
                'id' => $c->id,
                'type' => $c->type,
                'payload' => $c->payload,
            ])->values()->all(),
        ];
    }
}