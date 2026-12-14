<?php

namespace App\Http\Controllers\Api\V1\Integration;

use App\Http\Controllers\Controller;
use App\Models\Aggregator;
use App\Models\AggregatorSku;
use App\Models\Order;
use App\Services\CustomerService;
use App\Services\KitchenTicketService;
use App\Services\OrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Aggregator setup and order ingestion (req Phase 11).
 *
 * An ingested order is a NORMAL order: it takes the same OrderService path, so
 * it costs, fires to the kitchen and deducts stock exactly like a walk-in.
 * Only `order_type = aggregator` and the external reference distinguish it.
 */
class AggregatorController extends Controller
{
    public function __construct(
        protected OrderService $orders,
        protected KitchenTicketService $kitchen,
        protected CustomerService $customers,
    ) {
    }

    /* ---- Setup ---------------------------------------------------------- */

    public function index(Request $request): JsonResponse
    {
        // What each partner has actually sent through, which is the only real
        // measure of whether an integration is live or just configured.
        $orderCounts = Order::query()
            ->whereNotNull('aggregator_id')
            ->selectRaw('aggregator_id, COUNT(*) as c')
            ->groupBy('aggregator_id')
            ->pluck('c', 'aggregator_id');

        $all = Aggregator::withCount('skus')->orderBy('name')->get()->map(fn (Aggregator $a) => [
            'id' => $a->id,
            'name' => $a->name,
            'code' => $a->code,
            'is_active' => (bool) $a->is_active,
            'auto_accept' => (bool) $a->auto_accept,
            'mapped_skus' => (int) $a->skus_count,
            'orders_count' => (int) ($orderCounts[$a->id] ?? 0),
        ]);

        $search = mb_strtolower(trim((string) $request->query('q', '')));
        $status = (string) $request->query('status', '');
        $accept = (string) $request->query('accept', '');
        $mapping = (string) $request->query('mapping', '');

        $rows = $all
            ->when($search !== '', fn ($c) => $c->filter(
                fn (array $a) => str_contains(mb_strtolower($a['name']), $search)
                    || str_contains(mb_strtolower((string) $a['code']), $search),
            ))
            ->when($status !== '', fn ($c) => $c->filter(
                fn (array $a) => $a['is_active'] === ($status === 'active'),
            ))
            ->when($accept !== '', fn ($c) => $c->filter(
                fn (array $a) => $a['auto_accept'] === ($accept === 'auto'),
            ))
            ->when($mapping !== '', fn ($c) => $c->filter(
                fn (array $a) => $mapping === 'mapped' ? $a['mapped_skus'] > 0 : $a['mapped_skus'] === 0,
            ))
            ->values();

        return response()->json([
            'data' => $rows,
            'meta' => [
                'kpis' => [
                    'total' => $all->count(),
                    'active' => $all->where('is_active', true)->count(),
                    'mapped_skus' => (int) $all->sum('mapped_skus'),
                    'orders' => (int) $all->sum('orders_count'),
                    // Switched on but with nothing mapped: every order it sends
                    // will arrive with items nobody can price.
                    'unmapped' => $all->where('is_active', true)->where('mapped_skus', 0)->count(),
                ],
                'shown' => $rows->count(),
            ],
        ]);
    }

    /** Creating one returns its token ONCE — only the hash is stored. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', $this->uniqueName($request)],
            'auto_accept' => ['boolean'],
        ], ['name.unique' => 'An aggregator with this name already exists.']);

        // The code is an identifier: made here from the name, never typed, so
        // it cannot carry spaces or symbols or clash with another one.
        $data['code'] = $this->uniqueCode($data['name']);

        $token = Str::random(48);

        $aggregator = Aggregator::create($data + [
            'api_token' => hash('sha256', $token),
            'is_active' => true,
        ]);

        return response()->json([
            'data' => [
                'id' => $aggregator->id,
                'name' => $aggregator->name,
                // Shown once; we keep only the hash.
                'api_token' => $token,
            ],
        ], 201);
    }

    public function update(Request $request, Aggregator $aggregator): JsonResponse
    {
        // The code stays as it was made; renaming does not change it.
        $aggregator->update($request->validate([
            'name' => ['required', 'string', 'max:255', $this->uniqueName($request, $aggregator)],
            'is_active' => ['boolean'],
            'auto_accept' => ['boolean'],
        ], ['name.unique' => 'An aggregator with this name already exists.']));

        return response()->json(['data' => ['id' => $aggregator->id, 'name' => $aggregator->name]]);
    }

    /**
     * Remove an aggregator set up by mistake, with its SKU mappings. One that
     * has already sent orders keeps its history: deactivate it instead.
     */
    public function destroy(Aggregator $aggregator): JsonResponse
    {
        abort_if(
            Order::where('aggregator_id', $aggregator->id)->exists(),
            422,
            "{$aggregator->name} has already sent orders, so it can't be deleted. Deactivate it instead.",
        );

        $aggregator->delete();

        return response()->json(['message' => 'Aggregator deleted.']);
    }

    protected function uniqueName(Request $request, ?Aggregator $aggregator = null)
    {
        return Rule::unique('aggregators', 'name')
            ->where('tenant_id', $request->user()->tenant_id)
            ->ignore($aggregator?->id);
    }

    /** "Food Panda" -> food-panda, food-panda-2 if that is taken. */
    protected function uniqueCode(string $name): string
    {
        $base = Str::slug($name) ?: 'aggregator';
        $code = $base;
        for ($i = 2; Aggregator::where('code', $code)->exists(); $i++) {
            $code = "{$base}-{$i}";
        }

        return $code;
    }

    /* ---- SKU mapping ---------------------------------------------------- */

    public function skus(Aggregator $aggregator): JsonResponse
    {
        return response()->json([
            'data' => $aggregator->skus()->with('variant.menuItem')->get()->map(fn (AggregatorSku $s) => [
                'id' => $s->id,
                'external_sku' => $s->external_sku,
                'external_name' => $s->external_name,
                'menu_item_variant_id' => $s->menu_item_variant_id,
                'variant' => trim(($s->variant?->menuItem?->name ?? '').' ('.($s->variant?->name ?? '').')'),
            ]),
        ]);
    }

    public function storeSku(Request $request, Aggregator $aggregator): JsonResponse
    {
        $data = $request->validate([
            'external_sku' => ['required', 'string', 'max:100'],
            'external_name' => ['nullable', 'string', 'max:255'],
            'menu_item_variant_id' => ['required', Rule::exists('menu_item_variants', 'id')->where('tenant_id', $request->user()->tenant_id)],
        ]);

        $sku = $aggregator->skus()->updateOrCreate(
            ['external_sku' => $data['external_sku']],
            $data + ['tenant_id' => $aggregator->tenant_id],
        );

        return response()->json(['data' => ['id' => $sku->id]], 201);
    }

    public function destroySku(Aggregator $aggregator, AggregatorSku $sku): JsonResponse
    {
        abort_unless((int) $sku->aggregator_id === (int) $aggregator->id, 404);

        $sku->delete();

        return response()->json(['message' => 'Mapping removed.']);
    }

    /* ---- Ingestion ------------------------------------------------------ */

    /**
     * Take one order from an aggregator.
     *
     * Authenticated by the aggregator's own token rather than a user session,
     * because nobody is signed in at 2am when foodpanda pushes an order — see
     * the `aggregator.token` middleware, which also sets the tenant context.
     */
    public function ingest(Request $request): JsonResponse
    {
        /** @var Aggregator $aggregator */
        $aggregator = $request->attributes->get('aggregator');

        $data = $request->validate([
            'external_reference' => ['required', 'string', 'max:100'],
            'customer_name' => ['nullable', 'string', 'max:255'],
            'customer_phone' => ['nullable', 'string', 'max:64'],
            'notes' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.sku' => ['required', 'string', 'max:100'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.notes' => ['nullable', 'string', 'max:255'],
        ]);

        // Aggregators retry webhooks; the same reference must never become a
        // second order.
        $existing = Order::where('aggregator_id', $aggregator->id)
            ->where('external_reference', $data['external_reference'])
            ->first();

        if ($existing) {
            return response()->json([
                'data' => ['order_id' => $existing->id, 'order_number' => (int) $existing->order_number, 'duplicate' => true],
            ]);
        }

        // Map every SKU before creating anything — a partially-mapped order
        // would reach the kitchen missing items.
        $map = $aggregator->skus()->pluck('menu_item_variant_id', 'external_sku');
        $unmapped = collect($data['items'])->pluck('sku')->reject(fn ($sku) => $map->has($sku))->unique()->values();

        if ($unmapped->isNotEmpty()) {
            return response()->json([
                'message' => 'Unmapped SKUs — map them before sending this order.',
                'unmapped_skus' => $unmapped->all(),
            ], 422);
        }

        $order = DB::transaction(function () use ($aggregator, $data, $map, $request) {
            $customer = ! empty($data['customer_phone'])
                ? $this->customers->findOrCreateByPhone($data['customer_phone'], ['name' => $data['customer_name'] ?? null])
                : null;

            $order = $this->orders->open([
                'order_type' => Order::TYPE_AGGREGATOR,
                'customer_name' => $data['customer_name'] ?? $aggregator->name,
                'customer_phone' => $data['customer_phone'] ?? null,
                'customer_id' => $customer?->id,
                'notes' => $data['notes'] ?? null,
                'aggregator_id' => $aggregator->id,
                'external_reference' => $data['external_reference'],
            ]);

            $this->orders->syncItems($order, collect($data['items'])->map(fn ($line) => [
                'variant_id' => (int) $map[$line['sku']],
                'quantity' => (int) $line['quantity'],
                'modifiers' => [],
                'notes' => $line['notes'] ?? null,
            ])->all());

            return $order->refresh();
        });

        // Same kitchen path as any other order.
        if ($aggregator->auto_accept) {
            $this->kitchen->fire($order, null);
        }

        return response()->json([
            'data' => [
                'order_id' => $order->id,
                'order_number' => (int) $order->order_number,
                'total' => (int) $order->total,
                'fired_to_kitchen' => (bool) $aggregator->auto_accept,
                'duplicate' => false,
            ],
        ], 201);
    }
}
