<?php

namespace App\Http\Controllers\Api\V1\Register;

use App\Services\BusinessDayService;
use App\Http\Controllers\Controller;
use App\Models\CashMovement;
use App\Models\RegisterSession;
use App\Services\CashMovementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The cash-drawer ledger for a register session (req Phase 4): petty cash out,
 * payouts, safe drops, cash in and refunds. The ledger is append-only — rows are
 * never edited or deleted; a correction is a new opposing row (enforced in the
 * service, which also rejects writes to a closed session).
 */
class CashMovementController extends Controller
{
    public function __construct(protected CashMovementService $movements)
    {
    }

    /** This session's cash movements, newest first. */
    public function index(RegisterSession $session): JsonResponse
    {
        $session->loadMissing(['branch', 'movements.creator', 'movements.session.branch']);

        return response()->json([
            'data' => $session->movements->sortByDesc('id')->values()
                ->map(fn (CashMovement $m) => $this->payload($m)),
        ]);
    }

    /** Record one movement against an OPEN session. Direction is derived from the type. */
    public function store(Request $request, RegisterSession $session): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(CashMovement::types())],
            'amount' => ['required', 'integer', 'min:1'],
            'reason_code' => ['sometimes', 'nullable', 'string', 'max:64'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:500'],
            'attachment' => ['sometimes', 'nullable', 'string', 'max:2048'],
        ]);

        $movement = $this->movements->record(
            $session,
            $data['type'],
            (int) $data['amount'],
            $request->user(),
            $data['reason_code'] ?? null,
            $data['reason'] ?? null,
            $data['attachment'] ?? null,
        );

        return response()->json(['data' => $this->payload($movement)], 201);
    }

    protected function payload(CashMovement $m): array
    {
        return [
            'id' => $m->id,
            'branch_id' => $m->branch_id,
            'branch' => $m->session?->branch?->name,
            'register_session_id' => $m->register_session_id,
            'type' => $m->type,
            'direction' => $m->direction,
            'amount' => (int) $m->amount,
            'signed_amount' => $m->signedAmount(),
            'reason_code' => $m->reason_code,
            'reason' => $m->reason,
            'attachment' => $m->attachment,
            'created_by' => $m->creator?->name,
            'created_at' => BusinessDayService::localTime($m->created_at),
        ];
    }
}
