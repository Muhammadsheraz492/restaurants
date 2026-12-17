<?php

namespace App\Http\Controllers\Api\V1\Tables;

use App\Http\Controllers\Controller;
use App\Models\DiningTable;
use App\Models\Order;
use App\Models\TableSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Tables and the floor plan. `plan` is the one-shot read the floor screen
 * bootstraps from: every table with its live visit, so the plan can colour
 * itself without a request per table.
 */
class DiningTableController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = DiningTable::with(['floor.branch', 'branch'])
            ->withCount(['openOrders as open_orders_count' => fn ($q) => $q->holdingTable()])
            ->orderBy('number');

        if ($floorId = $request->query('floor_id')) {
            $query->where('floor_id', $floorId);
        }

        return response()->json([
            'data' => $query->get()->map(fn (DiningTable $t) => $this->payload($t) + [
                'has_open_order' => (int) $t->open_orders_count > 0,
            ]),
        ]);
    }

    /** Floor plan: tables + their open visit, for one floor or all of them. */
    public function plan(Request $request): JsonResponse
    {
        $query = DiningTable::with(['floor.branch', 'branch', 'openSession.waiter', 'openSession.orders.payments'])
            ->where('is_active', true)
            ->orderBy('number');

        if ($floorId = $request->query('floor_id')) {
            $query->where('floor_id', $floorId);
        }

        $tables = $query->get()->map(function (DiningTable $t) {
            $session = $t->openSession;
            $live = $session?->orders->where('status', '!=', Order::STATUS_VOIDED) ?? collect();
            $total = (int) $live->sum('total');
            $paid = (int) $live->sum(fn (Order $o) => $o->payments->sum('amount'));

            return $this->payload($t) + [
                'session' => $session ? [
                    'id' => $session->id,
                    'covers' => (int) $session->covers,
                    'waiter' => $session->waiter?->name,
                    'waiter_id' => $session->waiter_id,
                    'seated_at' => optional($session->seated_at)->toIso8601String(),
                    'minutes' => $session->turnMinutes(),
                    'orders' => $session->orders->count(),
                    'open_orders' => $session->orders->where('status', 'open')->count(),
                    'total' => $total,
                    'paid' => $paid,
                    'due' => max(0, $total - $paid),
                    'paid_up' => $live->isNotEmpty() && $live->every(fn (Order $o) => $o->status !== Order::STATUS_OPEN),
                ] : null,
            ];
        });

        return response()->json([
            'data' => $tables,
            'meta' => [
                'statuses' => DiningTable::statuses(),
                'occupied' => $tables->where('status', '!=', DiningTable::STATUS_FREE)->count(),
                'free' => $tables->where('status', DiningTable::STATUS_FREE)->count(),
                'branch_id' => $request->attributes->get('branch_id'),
                'branch' => $request->attributes->get('branch')?->name ?? 'All branches',
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $branchId = $this->activeBranchId($request);
        $data = $this->validated($request);

        // A table added from the list has no position yet. Every one used to
        // land on the same default spot and hide the others; give it the next
        // free place on the floor instead.
        if (! isset($data['x'], $data['y'])) {
            [$data['x'], $data['y']] = DiningTable::freeSpot(DiningTable::where('floor_id', $data['floor_id'])->get(['x', 'y']));
        }

        $table = DiningTable::create($data + ['branch_id' => $branchId]);

        return response()->json(['data' => $this->payload($table->fresh('floor'))], 201);
    }

    public function update(Request $request, DiningTable $diningTable): JsonResponse
    {
        $this->activeBranchId($request);
        $diningTable->update($this->validated($request, $diningTable));

        return response()->json(['data' => $this->payload($diningTable->fresh('floor'))]);
    }

    /**
     * Save dragged positions in bulk — the floor editor sends every moved table
     * in one request rather than one per drop.
     */
    public function positions(Request $request): JsonResponse
    {
        $branchId = $this->activeBranchId($request);
        $data = $request->validate([
            'tables' => ['required', 'array', 'min:1'],
            'tables.*.id' => ['required', $this->branchScopedExists($request, 'dining_tables')],
            'tables.*.x' => ['required', 'numeric', 'min:0', 'max:100'],
            'tables.*.y' => ['required', 'numeric', 'min:0', 'max:100'],
        ]);

        foreach ($data['tables'] as $row) {
            DiningTable::where('id', $row['id'])
                ->where(fn ($query) => $query->whereNull('branch_id')->orWhere('branch_id', $branchId))
                ->update([
                'x' => round((float) $row['x'], 2),
                'y' => round((float) $row['y'], 2),
                ]);
        }

        return response()->json(['message' => 'Layout saved.']);
    }

    public function destroy(DiningTable $diningTable): JsonResponse
    {
        abort_if(
            $diningTable->sessions()->where('status', TableSession::STATUS_OPEN)->exists(),
            422,
            'This table is occupied — close the visit first.'
        );

        // History keeps pointing at the table, so retire rather than delete once
        // it has been used.
        if ($diningTable->sessions()->exists()) {
            $diningTable->update(['is_active' => false]);

            return response()->json(['message' => 'Table has history and was retired instead of deleted.']);
        }

        $diningTable->delete();

        return response()->json(['message' => 'Table deleted.']);
    }

    protected function validated(Request $request, ?DiningTable $diningTable = null): array
    {
        $number = Rule::unique('dining_tables', 'number')
            ->where(fn ($query) => $query
                ->where('tenant_id', $request->user()->tenant_id)
                ->where('floor_id', $request->input('floor_id')));

        if ($diningTable) {
            $number->ignore($diningTable->id);
        }

        return $request->validate([
            'floor_id' => ['required', $this->branchScopedExists($request, 'floors')],
            'number' => ['required', 'string', 'max:50', $number],
            'seats' => ['nullable', 'integer', 'min:1', 'max:99'],
            'x' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'y' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'shape' => ['nullable', Rule::in(['square', 'round'])],
            'is_active' => ['boolean'],
        ], [
            'number.unique' => 'A table with this number already exists on this floor.',
        ]);
    }

    protected function payload(DiningTable $t): array
    {
        return [
            'id' => $t->id,
            'branch_id' => $t->branch_id,
            'branch' => $t->branch?->name ?? 'Shared',
            'floor_id' => $t->floor_id,
            'floor' => $t->floor?->name,
            'number' => $t->number,
            'seats' => (int) $t->seats,
            'x' => (float) $t->x,
            'y' => (float) $t->y,
            'shape' => $t->shape,
            'status' => $t->status,
            'is_active' => (bool) $t->is_active,
        ];
    }

    protected function activeBranchId(Request $request): int
    {
        $branchId = $request->attributes->get('branch_id');

        abort_unless($branchId !== null, 422, 'Select a specific branch before creating or updating tables.');

        return (int) $branchId;
    }

    protected function branchScopedExists(Request $request, string $table): \Illuminate\Validation\Rules\Exists
    {
        return Rule::exists($table, 'id')
            ->where('tenant_id', $request->user()->tenant_id)
            ->where(fn ($query) => $query
                ->whereNull('branch_id')
                ->orWhere('branch_id', $request->attributes->get('branch_id')));
    }
}
