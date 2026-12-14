<?php

namespace App\Http\Controllers\Api\V1\Kitchen;

use App\Http\Controllers\Controller;
use App\Models\KitchenTicket;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Station;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * CRUD for kitchen/prep stations plus the item→station routing map. The map is
 * edited per station: which menu items are prepared here.
 */
class StationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $stations = Station::with('branch')->withCount(['menuItems', 'tickets'])
            ->orderBy('sort_order')->orderBy('id')->get();

        $visible = $stations;

        if ($request->filled('is_active')) {
            $visible = $visible->where('is_active', $request->boolean('is_active'))->values();
        }
        if ($q = trim((string) $request->query('q'))) {
            $needle = mb_strtolower($q);
            $visible = $visible->filter(fn (Station $s) => str_contains(
                mb_strtolower($s->name.' '.$s->code.' '.$s->printer_target),
                $needle,
            ))->values();
        }

        // An item routed nowhere falls back to the default station — and with
        // no default at all it reaches no screen, which is the one number a
        // kitchen manager needs to see before service.
        $routed = MenuItem::whereHas('stations')->count();
        $unrouted = MenuItem::where('is_active', true)->whereDoesntHave('stations')->count();

        return response()->json([
            'data' => $visible->map(fn (Station $s) => $this->payload($s))->values(),
            'meta' => [
                // Counted over EVERY station, not the filtered list.
                'kpis' => [
                    'total' => $stations->count(),
                    'active' => $stations->where('is_active', true)->count(),
                    'routed_items' => $routed,
                    'unrouted_items' => $unrouted,
                    'default_station' => $stations->firstWhere('is_default')?->name,
                ],
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validateData($request);
        $branchId = $this->activeBranchId($request);
        // A blank code is derived from the name, the way an item's SKU is.
        $data['code'] = $data['code'] ?? null ?: $this->uniqueCode($data['name'], $branchId);
        $data['branch_id'] = $branchId;

        $station = Station::create($data);
        $this->enforceSingleDefault($station);

        return response()->json(['data' => $this->payload($station->refresh())], 201);
    }

    /**
     * One station in full: what it is, what routes here, and what it has worked.
     */
    public function show(Station $station): JsonResponse
    {
        $station->loadCount(['menuItems', 'tickets']);

        $items = $station->menuItems()
            ->with(['category', 'stations'])
            ->orderBy('menu_items.name')
            ->get()
            ->map(fn (MenuItem $i) => [
                'id' => $i->id,
                'name' => $i->name,
                'sku' => $i->sku,
                'category' => $i->category?->name,
                'is_active' => (bool) $i->is_active,
                // An item routed to more than one station is fired to the
                // DEFAULT one instead, so the screen has to say so.
                'other_stations' => $i->stations
                    ->where('id', '!=', $station->id)
                    ->pluck('name')
                    ->values()
                    ->all(),
            ])->values();

        $tickets = $station->tickets()
            ->latest('id')
            ->limit(20)
            ->get()
            ->map(fn (KitchenTicket $t) => [
                'id' => $t->id,
                'order_number' => $t->order_number,
                'table_label' => $t->table_label,
                'status' => $t->status,
                'round' => $t->round,
                'created_at' => optional($t->created_at)->toIso8601String(),
                'bumped_at' => optional($t->bumped_at)->toIso8601String(),
                'prep_seconds' => $this->prepSeconds($t),
            ])->values();

        $prepTimes = $tickets->pluck('prep_seconds')->filter(fn ($s) => $s !== null);

        return response()->json([
            'data' => array_merge($this->payload($station), [
                'menu_items' => $items,
                'recent_tickets' => $tickets,
                'kpis' => [
                    'items_routed' => $station->menu_items_count,
                    'ambiguous_items' => $items->filter(fn (array $i) => $i['other_stations'] !== [])->count(),
                    'tickets_total' => $station->tickets_count,
                    'open_now' => $station->tickets()
                        ->whereIn('status', [KitchenTicket::STATUS_NEW, KitchenTicket::STATUS_PREPARING])
                        ->where(function ($query) {
                            $query->whereNull('order_id')
                                ->orWhereHas('order', fn ($order) => $order->where('status', '!=', Order::STATUS_VOIDED));
                        })
                        ->count(),
                    // Averaged over the tickets shown below, not all of history.
                    'recent_avg_seconds' => $prepTimes->isEmpty() ? null : (int) round($prepTimes->avg()),
                ],
            ]),
        ]);
    }

    /** Start (or fire) to bump, in seconds — null while a ticket is still open. */
    protected function prepSeconds(KitchenTicket $ticket): ?int
    {
        if (! $ticket->bumped_at) {
            return null;
        }

        $from = $ticket->prep_started_at ?? $ticket->created_at;

        return $from ? max(0, $from->diffInSeconds($ticket->bumped_at)) : null;
    }

    public function update(Request $request, Station $station): JsonResponse
    {
        $station->update($this->validateData($request, $station));
        $this->enforceSingleDefault($station);

        return response()->json(['data' => $this->payload($station->refresh())]);
    }

    public function destroy(Station $station): JsonResponse
    {
        $tickets = $station->tickets()->count();

        if ($tickets > 0) {
            return response()->json([
                'message' => "This station has worked {$tickets} ticket(s). Deleting it would erase them from the kitchen reports — deactivate it instead.",
            ], 422);
        }

        $station->delete();

        return response()->json(['message' => 'Station deleted.']);
    }

    /** The menu item ids currently routed to this station. */
    public function menuItems(Station $station): JsonResponse
    {
        return response()->json([
            'data' => ['menu_item_ids' => $station->menuItems()->pluck('menu_items.id')->all()],
        ]);
    }

    /** Replace this station's routed menu items. */
    public function syncMenuItems(Request $request, Station $station): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;
        $data = $request->validate([
            'menu_item_ids' => ['present', 'array'],
            'menu_item_ids.*' => ['integer', Rule::exists('menu_items', 'id')->where('tenant_id', $tenantId)],
        ]);

        // The pivot carries tenant_id, so attach with it stamped on each row.
        $payload = collect($data['menu_item_ids'])
            ->mapWithKeys(fn ($id) => [(int) $id => ['tenant_id' => $tenantId]])
            ->all();
        $station->menuItems()->sync($payload);

        return response()->json([
            'data' => ['menu_item_ids' => $station->menuItems()->pluck('menu_items.id')->all()],
        ]);
    }
    protected function uniqueCode(string $name, int $branchId): string
    {
        $slug = preg_replace('/-+/', '-', preg_replace('/[^A-Za-z0-9]+/', '-', $name));
        $base = mb_strtoupper(trim(mb_substr($slug, 0, 16), '-')) ?: 'STATION';

        $code = $base;
        $i = 1;
        while (Station::where('branch_id', $branchId)->where('code', $code)->exists()) {
            $code = $base.'-'.(++$i);
        }

        return $code;
    }

    /** Only one station may be the default fallback; clear the others. */
    protected function enforceSingleDefault(Station $station): void
    {
        if ($station->is_default) {
            Station::withoutGlobalScopes()
                ->where('tenant_id', $station->tenant_id)
                ->where(function ($query) use ($station) {
                    $station->branch_id === null
                        ? $query->whereNull('branch_id')
                        : $query->where('branch_id', $station->branch_id);
                })
                ->where('id', '!=', $station->id)
                ->where('is_default', true)
                ->update(['is_default' => false]);
        }
    }

    protected function validateData(Request $request, ?Station $station = null): array
    {
        $required = $station ? 'sometimes' : 'required';
        $tenantId = $request->user()->tenant_id;
        $branchId = $station?->branch_id ?? $this->activeBranchId($request);

        // One station per name and per code: the code routes items and names
        // the printer, and two identical names cannot be told apart anywhere.
        $unique = fn (string $column) => Rule::unique('stations', $column)
            ->where('tenant_id', $tenantId)
            ->where('branch_id', $branchId)
            ->ignore($station?->id);

        return $request->validate([
            'name' => [$required, 'string', 'max:255', $unique('name')],
            'code' => ['sometimes', 'nullable', 'string', 'max:64', $unique('code')],
            'color' => ['sometimes', 'nullable', 'string', 'regex:/^#?[0-9A-Fa-f]{6}$/'],
            'printer_target' => ['sometimes', 'nullable', 'string', 'max:255'],
            'is_default' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:99999'],
        ], [
            'name.unique' => 'A station with this name already exists.',
            'code.unique' => 'A station with this code already exists.',
        ]);
    }

    protected function payload(Station $s): array
    {
        $s->loadMissing('branch');

        return [
            'id' => $s->id,
            'name' => $s->name,
            'code' => $s->code,
            'color' => $s->color,
            'printer_target' => $s->printer_target,
            'branch_id' => $s->branch_id,
            'branch' => $s->branch?->name,
            'is_default' => $s->is_default,
            'is_active' => $s->is_active,
            'sort_order' => $s->sort_order,
            'menu_items_count' => $s->menu_items_count ?? $s->menuItems()->count(),
            'tickets_count' => $s->tickets_count ?? $s->tickets()->count(),
        ];
    }

    protected function activeBranchId(Request $request): int
    {
        $branchId = $request->attributes->get('branch_id');

        abort_unless($branchId !== null, 422, 'Select a specific branch before creating a kitchen station.');

        return (int) $branchId;
    }
}
