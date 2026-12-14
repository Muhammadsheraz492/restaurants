<?php

namespace App\Http\Controllers\Api\V1\Integration;

use App\Services\BusinessDayService;
use App\Http\Controllers\Controller;
use App\Jobs\SubmitFiscalInvoice;
use App\Models\FiscalInvoice;
use App\Models\FiscalProfile;
use App\Rules\SafeOutboundUrl;
use App\Services\FiscalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Fiscal registration, the submission queue and the daily reconciliation
 * report (req Phase 11).
 */
class FiscalController extends Controller
{
    public function __construct(protected FiscalService $fiscal)
    {
    }

    /** The tenant's fiscal profile. Credentials are never returned. */
    public function profile(): JsonResponse
    {
        $profile = FiscalProfile::first();

        return response()->json([
            'data' => $profile ? [
                'id' => $profile->id,
                'provider' => $profile->provider,
                'is_enabled' => (bool) $profile->is_enabled,
                'environment' => $profile->environment,
                'pos_id' => $profile->pos_id,
                'endpoint' => $profile->endpoint,
                'has_credentials' => ! empty($profile->credentials),
                'is_live' => $profile->isLive(),
            ] : null,
            'meta' => [
                'providers' => ['fbr' => 'FBR (Pakistan)', 'none' => 'Local (no authority)'],
                'environments' => ['sandbox', 'production'],
            ],
        ]);
    }

    public function saveProfile(Request $request): JsonResponse
    {
        $data = $request->validate([
            'provider' => ['required', Rule::in(['fbr', 'none'])],
            'is_enabled' => ['boolean'],
            'environment' => ['required', Rule::in(['sandbox', 'production'])],
            'pos_id' => ['nullable', 'string', 'max:100'],
            'endpoint' => ['nullable', 'string', 'max:255', 'url:https', new SafeOutboundUrl(config('security.fiscal_allowed_hosts'))],
            // Write-only: sent when rotating, never read back.
            'credentials' => ['sometimes', 'array'],
        ], [
            'endpoint.url' => 'The endpoint must be a full https:// address.',
        ]);

        $profile = FiscalProfile::first();

        // Filing with the authority is switched on only when it can work:
        // a provider to file with, and - for live filing - the POS id and the
        // credentials the authority issued (already stored ones count).
        if ($data['is_enabled'] ?? false) {
            $errors = [];
            if ($data['provider'] === 'none') {
                $errors['provider'] = 'Choose FBR before switching on invoice filing.';
            } elseif ($data['environment'] === 'production') {
                if (blank($data['pos_id'] ?? null)) {
                    $errors['pos_id'] = 'Enter the FBR POS registration id before filing live.';
                }
                $hasCredentials = ! empty($data['credentials'] ?? null) || ! empty($profile?->credentials);
                if (! $hasCredentials) {
                    $errors['credentials'] = 'Add the FBR credentials before filing live.';
                }
            }
            if ($errors) {
                throw ValidationException::withMessages($errors);
            }
        }

        if ($profile) {
            // Omitting credentials leaves the stored ones untouched, so saving
            // the form does not wipe them.
            $profile->update(collect($data)->except(
                array_key_exists('credentials', $data) ? [] : ['credentials']
            )->all());
        } else {
            $profile = FiscalProfile::create($data);
        }

        return $this->profile();
    }

    /** The submission log, newest first. */
    public function invoices(Request $request): JsonResponse
    {
        $from = $request->query('from');
        $to = $request->query('to');

        // The date window is what the KPIs are counted over; the status and
        // search boxes only narrow the table. A "12 failed" that shrank to 0
        // the moment you filtered to `submitted` was measuring the filter.
        $window = fn () => FiscalInvoice::query()
            ->when($from, fn ($q, $v) => $q->whereDate('business_date', '>=', $v))
            ->when($to, fn ($q, $v) => $q->whereDate('business_date', '<=', $v));

        $counts = $window()
            ->selectRaw('status, COUNT(*) as c')
            ->groupBy('status')
            ->pluck('c', 'status');

        $query = $window()->with('order')->latest('id');

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }
        // Chasing one receipt: the order number is what the guest is holding.
        if ($search = trim((string) $request->query('q', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('fiscal_number', 'like', "%{$search}%")
                    ->orWhereHas('order', fn ($o) => $o->where('order_number', 'like', "%{$search}%"));
            });
        }

        $rows = $query->limit(300)->get();

        return response()->json([
            'data' => $rows->map(fn (FiscalInvoice $r) => [
                'id' => $r->id,
                'order_number' => (int) ($r->order?->order_number ?? 0),
                'business_date' => optional($r->business_date)->toDateString(),
                'status' => $r->status,
                'fiscal_number' => $r->fiscal_number,
                'provider' => $r->provider,
                'attempts' => (int) $r->attempts,
                'submitted_at' => BusinessDayService::localTime($r->submitted_at),
                'last_error' => $r->last_error,
                'total' => (int) ($r->order?->total ?? 0),
            ]),
            'meta' => [
                'statuses' => FiscalInvoice::statuses(),
                'shown' => $rows->count(),
                'kpis' => [
                    'total' => (int) $counts->sum(),
                    'pending' => (int) ($counts[FiscalInvoice::STATUS_PENDING] ?? 0),
                    'submitted' => (int) ($counts[FiscalInvoice::STATUS_SUBMITTED] ?? 0),
                    'failed' => (int) ($counts[FiscalInvoice::STATUS_FAILED] ?? 0),
                    'skipped' => (int) ($counts[FiscalInvoice::STATUS_SKIPPED] ?? 0),
                ],
                // Kept for the tab badges, which read these by name.
                'pending' => (int) ($counts[FiscalInvoice::STATUS_PENDING] ?? 0),
                'failed' => (int) ($counts[FiscalInvoice::STATUS_FAILED] ?? 0),
            ],
        ]);
    }

    /** Re-queue a failed or stuck submission. */
    public function retry(Request $request, FiscalInvoice $fiscalInvoice): JsonResponse
    {
        abort_if(
            $fiscalInvoice->status === FiscalInvoice::STATUS_SUBMITTED,
            422,
            'That invoice has already been fiscalised.'
        );

        $fiscalInvoice->update(['status' => FiscalInvoice::STATUS_PENDING, 'last_error' => null]);
        SubmitFiscalInvoice::dispatch($fiscalInvoice->id, $request->user()->tenant_id);

        return response()->json(['message' => 'Re-queued for submission.']);
    }

    /** Daily reconciliation: sales versus what the authority actually has. */
    public function reconciliation(Request $request): JsonResponse
    {
        $from = $request->query('from', BusinessDayService::today());
        $to = $request->query('to', BusinessDayService::today());

        $result = $this->fiscal->reconcile($from, $to);

        return response()->json([
            'data' => $result['rows'],
            'meta' => $result['totals'] + ['from' => $from, 'to' => $to],
        ]);
    }
}
