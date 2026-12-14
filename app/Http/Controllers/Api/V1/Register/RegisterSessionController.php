<?php

namespace App\Http\Controllers\Api\V1\Register;

use App\Services\BusinessDayService;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\RegisterSession;
use App\Models\User;
use App\Services\PrintingService;
use App\Services\RegisterSessionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Cashier till sessions (req Phase 4). Drives the drawer handshake — a manager
 * opens a drawer for a cashier, the cashier verifies the float, the cashier
 * declares a blind closing count, the manager verifies it and closes — and
 * serves the X (mid-shift read) and Z (close) reports.
 *
 * Blind close is honored end-to-end: the compact session payload never exposes
 * expected_cash while a session is open. Expected + variance appear only after
 * close(), which takes the counted cash first and computes them server-side.
 */
class RegisterSessionController extends Controller
{
    public function __construct(
        protected RegisterSessionService $sessions,
        protected PrintingService $printing,
    ) {
    }

    /** Recent sessions for the tenant, newest first (optional status/date/cashier filters). */
    public function index(Request $request): JsonResponse
    {
        $query = RegisterSession::with(['cashier', 'opener', 'closer', 'branch'])->latest('opened_at');

        // Seeing other people's drawers is its own permission. Without it a
        // cashier's list is their own history and nothing else.
        if (! $request->user()->can('pos.supervision.view')) {
            $query->where('cashier_id', $request->user()->id);
        }

        if ($status = $request->query('status')) {
            // `live` is everything still in play — a manager needs to see the
            // drawers that are merely open, not just the ones handed in, or a
            // cashier who left without declaring is invisible to them.
            $status === 'live'
                ? $query->where('status', '!=', RegisterSession::STATUS_CLOSED)
                : $query->where('status', $status);
        }
        if ($date = $request->query('business_date')) {
            $query->whereDate('business_date', $date);
        }
        if ($cashier = $request->query('cashier_id')) {
            $query->where('cashier_id', $cashier);
        }

        return response()->json([
            'data' => $query->get()->map(fn (RegisterSession $s) => $this->payload($s)),
        ]);
    }

    /**
     * The caller's own live drawer whatever state it is in — pending, open or
     * waiting on a manager — so the till can tell them what to do next.
     * Expected cash stays hidden until close.
     */
    public function current(Request $request): JsonResponse
    {
        $session = $this->sessions->liveFor($request->user());

        return response()->json(['data' => $session ? $this->payload($session) : null]);
    }

    /** Cash and bank accounts available to fund a petty-cash assignment. */
    public function sources(): JsonResponse
    {
        return response()->json(['data' => Account::query()
            ->where('is_active', true)
            ->where(fn ($query) => $query->where('is_cash', true)->orWhere('is_bank_account', true))
            ->orderBy('code')
            ->get(['id', 'code', 'name', 'is_cash', 'is_bank_account'])]);
    }

    /**
     * A manager opens a drawer FOR a cashier with a set float. It starts
     * PENDING — the cashier has to count the cash before they can sell.
     */
    public function store(Request $request): JsonResponse
    {
        $branchId = $this->activeBranchId($request);
        $data = $request->validate([
            'cashier_id' => ['required', 'integer', $this->branchUserExists($request, $branchId)],
            'opening_float' => ['required', 'integer', 'min:0'],
            'source_account_id' => ['sometimes', 'nullable', Rule::exists('accounts', 'id')->where(fn ($q) => $q->where('tenant_id', $request->user()->tenant_id)->where('is_active', true)->where(function ($q) {
                $q->where('is_cash', true)->orWhere('is_bank_account', true);
            }))],
            'terminal' => ['sometimes', 'nullable', 'string', 'max:255'],
            'notes' => ['sometimes', 'nullable', 'string'],
        ]);

        // Tenant-scoped, so a cashier id from another restaurant resolves to
        // nothing rather than to somebody else's staff.
        $cashier = User::findOrFail($data['cashier_id']);

        $session = $this->sessions->openFor(
            $cashier,
            $request->user(),
            (int) $data['opening_float'],
            $data['terminal'] ?? null,
            $data['notes'] ?? null,
            $data['source_account_id'] ?? null,
            $branchId,
        );

        return response()->json(['data' => $this->payload($session)], 201);
    }

    /**
     * The cashier counts the opening float and starts their shift. A mismatch
     * is recorded rather than blocking — the till still opens, and the
     * discrepancy is on the record from minute one.
     */
    public function staff(Request $request): JsonResponse
    {
        $branchId = $request->attributes->get('branch_id');
        $branchIds = $branchId === null ? $request->user()->accessibleBranchIds() : collect([(int) $branchId]);

        $query = User::where('is_active', true)->orderBy('name');
        if ($branchIds !== null) {
            $ids = $branchIds->map(fn ($id) => (int) $id)->values()->all();
            $query->where(function ($users) use ($ids) {
                $users->whereIn('branch_id', $ids)
                    ->orWhereExists(fn ($membership) => $membership
                        ->selectRaw('1')
                        ->from('branch_user')
                        ->whereColumn('branch_user.user_id', 'users.id')
                        ->whereIn('branch_user.branch_id', $ids));
            });
        }

        return response()->json([
            'data' => $query->get(['id', 'name', 'branch_id'])
                ->map(fn ($u) => ['id' => $u->id, 'name' => $u->name])->values(),
        ]);
    }

    public function verify(Request $request, RegisterSession $session): JsonResponse
    {
        $data = $request->validate([
            'counted_float' => ['required', 'integer', 'min:0'],
            'notes' => ['sometimes', 'nullable', 'string'],
        ]);

        $session = $this->sessions->verify(
            $session,
            $request->user(),
            (int) $data['counted_float'],
            $data['notes'] ?? null,
        );

        return response()->json(['data' => $this->payload($session)]);
    }

    /**
     * The cashier's blind end-of-day count. The response deliberately carries
     * no expected figure — that is the manager's to see at close.
     */
    public function declare(Request $request, RegisterSession $session): JsonResponse
    {
        $data = $request->validate([
            'declared_cash' => ['required', 'integer', 'min:0'],
            'notes' => ['sometimes', 'nullable', 'string'],
        ]);

        $session = $this->sessions->declare(
            $session,
            $request->user(),
            (int) $data['declared_cash'],
            $data['notes'] ?? null,
        );

        return response()->json([
            'data' => $this->payload($session),
            'message' => 'Count submitted. A manager will verify the cash and close your drawer.',
        ]);
    }

    public function show(RegisterSession $session): JsonResponse
    {
        return response()->json(['data' => $this->payload($session)]);
    }

    /** X-report: a mid-shift reconciliation read. Returns the summary and (by default) queues a printed copy. */
    public function xReport(Request $request, RegisterSession $session): JsonResponse
    {
        $summary = $this->sessions->summary($session, 'X');

        $job = $request->boolean('print', true)
            ? $this->printing->queueReport($session, $summary)
            : null;

        return response()->json(['data' => $summary, 'print_job_id' => $job?->id]);
    }

    /**
     * Scrap a drawer the cashier never took up — opened for the wrong person,
     * or with the wrong float. Refused once it has been verified.
     */
    public function destroy(RegisterSession $session): JsonResponse
    {
        $this->sessions->cancel($session);

        return response()->json(['message' => 'Drawer cancelled.']);
    }

    /**
     * A manager verifies the cash and closes the drawer. `counted_cash` is
     * optional when the cashier has declared — leaving it out accepts their
     * figure, sending a different one means the manager recounted, and both stay
     * on the record. Closing a drawer that was never handed in REQUIRES it.
     * The Z-report is queued for printing.
     */
    public function close(Request $request, RegisterSession $session): JsonResponse
    {
        $data = $request->validate([
            'counted_cash' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'notes' => ['sometimes', 'nullable', 'string'],
        ]);

        $session = $this->sessions->close(
            $session,
            $request->user(),
            isset($data['counted_cash']) ? (int) $data['counted_cash'] : null,
            $data['notes'] ?? null,
        );

        $summary = $this->sessions->summary($session, 'Z');
        $job = $this->printing->queueReport($session, $summary);

        return response()->json(['data' => $summary, 'print_job_id' => $job?->id]);
    }

    /**
     * Compact session payload.
     *
     * Two things stay hidden from the cashier and are only filled in for
     * somebody who may close a drawer: the expected cash, and the variance
     * against it. That is what keeps the end-of-day count blind — the cashier
     * commits to their own number without being able to work out the target.
     */
    protected function payload(RegisterSession $session): array
    {
        $session->loadMissing(['cashier', 'opener', 'closer', 'branch', 'sourceAccount']);

        $viewer = request()->user();
        $closed = ! $session->isLive();

        // Someone who can close a drawer needs to see what should be in it —
        // otherwise "verify the cash" is guesswork. But never in their OWN live
        // drawer: a person holding both halves of the handshake would be shown
        // the target before declaring, and the blind count stops being blind.
        $mayReconcile = $viewer?->can('pos.supervision.close') ?? false;

        return [
            'id' => $session->id,
            'status' => $session->status,
            'terminal' => $session->terminal,
            'business_date' => optional($session->business_date)->toDateString(),
            'cashier_id' => $session->cashier_id,
            'cashier' => $session->cashier?->name,
            'branch_id' => $session->branch_id,
            'branch' => $session->branch?->name,
            // The letterhead this till prints under. It rides on the session
            // rather than on every order payload: the till fetches this once on
            // load, and the KOT it builds in the browser then carries the same
            // name over the door as the receipt the server renders.
            'print_header' => app(\App\Services\ReceiptRenderer::class)
                ->headerFor($session->branch, $session->tenant_id),
            'source_account_id' => $session->source_account_id,
            'source_account' => $session->sourceAccount ? [
                'id' => $session->sourceAccount->id,
                'code' => $session->sourceAccount->code,
                'name' => $session->sourceAccount->name,
            ] : null,
            'opening_journal_reference' => $session->opening_journal_reference,
            'closing_journal_reference' => $session->closing_journal_reference,
            'is_mine' => $viewer !== null && $session->cashier_id === $viewer->id,

            // Opening: what the manager put in, what the cashier counted.
            'opening_float' => (int) $session->opening_float,
            'counted_float' => $session->counted_float !== null ? (int) $session->counted_float : null,
            'float_variance' => $session->float_variance !== null ? (int) $session->float_variance : null,
            'opened_by' => $session->opener?->name,
            'opened_at' => BusinessDayService::localTime($session->opened_at),
            'verified_at' => BusinessDayService::localTime($session->verified_at),

            // Closing: the cashier's blind declaration is visible to them (they
            // typed it); expected and variance are not.
            'declared_cash' => $session->declared_cash !== null ? (int) $session->declared_cash : null,
            'declared_at' => BusinessDayService::localTime($session->declared_at),
            'cash_sales' => ($closed || $mayReconcile) ? $this->sessions->cashSales($session) : null,
            'cash_in' => ($closed || $mayReconcile)
                ? (int) $session->movements()->where('direction', \App\Models\CashMovement::DIRECTION_IN)->sum('amount') : null,
            'cash_out' => ($closed || $mayReconcile)
                ? (int) $session->movements()->where('direction', \App\Models\CashMovement::DIRECTION_OUT)->sum('amount') : null,
            'expected_cash' => $closed && $session->expected_cash !== null
                ? (int) $session->expected_cash
                : ($mayReconcile ? $this->sessions->expectedCash($session) : null),
            'handovers' => $this->sessions->handovers($session),
            'counted_cash' => $closed && $session->counted_cash !== null ? (int) $session->counted_cash : null,
            'variance' => $closed && $session->variance !== null ? (int) $session->variance : null,

            'closed_at' => BusinessDayService::localTime($session->closed_at),
            'closed_by' => $session->closer?->name,
            'notes' => $session->notes,
        ];
    }

    protected function activeBranchId(Request $request): int
    {
        $branchId = $request->attributes->get('branch_id');

        abort_unless($branchId !== null, 422, 'Select a specific branch before opening petty cash.');

        return (int) $branchId;
    }

    protected function branchUserExists(Request $request, int $branchId): \Illuminate\Validation\Rules\Exists
    {
        return Rule::exists('users', 'id')
            ->where('tenant_id', $request->user()->tenant_id)
            ->where('is_active', true)
            ->where(function ($users) use ($branchId) {
                $users->where('branch_id', $branchId)
                    ->orWhereExists(fn ($membership) => $membership
                        ->selectRaw('1')
                        ->from('branch_user')
                        ->whereColumn('branch_user.user_id', 'users.id')
                        ->where('branch_user.branch_id', $branchId));
            });
    }
}