<?php

namespace App\Http\Controllers\Api\V1\Tables;

use App\Http\Controllers\Concerns\PagedIndex;
use App\Http\Controllers\Controller;
use App\Models\Approval;
use App\Models\DiningTable;
use App\Models\TableSession;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\TableService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * The waiter flow (req Phase 7): seat, transfer, merge, close.
 *
 * Transfers — of a table or of a waiter — are approval-logged, as req.md
 * requires: they move money and responsibility between people.
 */
class TableSessionController extends Controller
{
    use PagedIndex;

    public function __construct(
        protected TableService $tables,
        protected ApprovalService $approvals,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $query = TableSession::with(['diningTable.floor.branch', 'diningTable.branch', 'waiter'])->latest('seated_at');

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }
        if ($date = $request->query('business_date')) {
            $query->whereDate('business_date', $date);
        }

        [$rows, $pagination] = $this->pageOf($request, $query, 200);

        return response()->json([
            'data' => $rows->map(fn (TableSession $s) => $this->payload($s)),
            'meta' => ['pagination' => $pagination],
        ]);
    }

    public function show(TableSession $tableSession): JsonResponse
    {
        return response()->json(['data' => $this->payload($tableSession, true)]);
    }

    /** Seat guests — the start of the visit. */
    public function store(Request $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        $data = $request->validate([
            'dining_table_id' => ['required', $this->branchScopedExists($request, 'dining_tables')],
            'covers' => ['nullable', 'integer', 'min:1', 'max:99'],
            'waiter_id' => ['nullable', Rule::exists('users', 'id')->where('tenant_id', $tenantId)],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $table = DiningTable::findOrFail($data['dining_table_id']);

        try {
            $session = $this->tables->seat($table, [
                'covers' => $data['covers'] ?? 1,
                'waiter_id' => $data['waiter_id'] ?? null,
                'notes' => $data['notes'] ?? null,
                'opened_by' => $request->user()->id,
            ]);
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['data' => $this->payload($session)], 201);
    }

    /** Change the head count part-way through a visit. */
    public function update(Request $request, TableSession $tableSession): JsonResponse
    {
        $data = $request->validate([
            'covers' => ['required', 'integer', 'min:1', 'max:99'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        abort_unless($tableSession->isOpen(), 422, 'That table visit is already closed.');

        $tableSession->update($data);

        return response()->json(['data' => $this->payload($tableSession->fresh(['diningTable', 'waiter']))]);
    }

    /** Move the guests to another table. Reason required, and logged. */
    public function transferTable(Request $request, TableSession $tableSession): JsonResponse
    {
        $data = $request->validate([
            'dining_table_id' => ['required', $this->branchScopedExists($request, 'dining_tables')],
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $target = DiningTable::findOrFail($data['dining_table_id']);

        $this->approvals->record(
            Approval::ACTION_TRANSFER, $data['reason'], $request->user(), $tableSession,
            ['type' => 'table', 'to_table' => $target->number],
        );

        try {
            $session = $this->tables->transferTable($tableSession, $target);
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['data' => $this->payload($session)]);
    }

    /** Hand the table to another waiter. Reason required, and logged. */
    public function transferWaiter(Request $request, TableSession $tableSession): JsonResponse
    {
        $data = $request->validate([
            'waiter_id' => ['required', Rule::exists('users', 'id')->where('tenant_id', $request->user()->tenant_id)],
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $waiter = User::findOrFail($data['waiter_id']);

        $this->approvals->record(
            Approval::ACTION_TRANSFER, $data['reason'], $request->user(), $tableSession,
            ['type' => 'waiter', 'to_waiter' => $waiter->name],
        );

        try {
            $session = $this->tables->transferWaiter($tableSession, $waiter);
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['data' => $this->payload($session)]);
    }

    /** Push two tables together onto one bill. */
    public function merge(Request $request, TableSession $tableSession): JsonResponse
    {
        $data = $request->validate([
            'into_session_id' => ['required', $this->branchScopedExists($request, 'table_sessions')],
        ]);

        $target = TableSession::findOrFail($data['into_session_id']);

        try {
            $session = $this->tables->merge($tableSession, $target);
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['data' => $this->payload($session)]);
    }

    /** End the visit and free the table. */
    public function close(Request $request, TableSession $tableSession): JsonResponse
    {
        try {
            $session = $this->tables->close($tableSession, $request->user()->id);
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['data' => $this->payload($session)]);
    }

    protected function payload(TableSession $s, bool $withOrders = false): array
    {
        $s->loadMissing(['diningTable.floor.branch', 'diningTable.branch', 'waiter']);

        $data = [
            'id' => $s->id,
            'branch_id' => $s->branch_id ?? $s->diningTable?->branch_id,
            'branch' => $s->diningTable?->branch?->name ?? 'Shared',
            'dining_table_id' => $s->dining_table_id,
            'table' => $s->diningTable?->number,
            'floor' => $s->diningTable?->floor?->name,
            'waiter_id' => $s->waiter_id,
            'waiter' => $s->waiter?->name,
            'covers' => (int) $s->covers,
            'status' => $s->status,
            'business_date' => optional($s->business_date)->toDateString(),
            'seated_at' => optional($s->seated_at)->toIso8601String(),
            'closed_at' => optional($s->closed_at)->toIso8601String(),
            'minutes' => $s->turnMinutes(),
            'merged_into_id' => $s->merged_into_id,
            'notes' => $s->notes,
        ];

        if ($withOrders) {
            $data['orders'] = $s->orders()->get()->map(fn ($o) => [
                'id' => $o->id,
                'order_number' => (int) $o->order_number,
                'status' => $o->status,
                'total' => (int) $o->total,
                'confirmed_at' => optional($o->confirmed_at)->toIso8601String(),
            ])->all();
        }

        return $data;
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
