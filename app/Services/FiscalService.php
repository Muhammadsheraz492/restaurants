<?php

namespace App\Services;

use App\Jobs\SubmitFiscalInvoice;
use App\Models\FiscalInvoice;
use App\Models\FiscalProfile;
use App\Models\Order;
use App\Services\Fiscal\FbrFiscalDriver;
use App\Services\Fiscal\FiscalDriver;
use App\Services\Fiscal\NullFiscalDriver;
use App\Support\OutboundUrl;
use RuntimeException;

/**
 * Fiscalisation (req Phase 11).
 *
 * The rule that shapes everything here: **the sale must complete and print even
 * when the authority is down**. So checkout only ever writes a `pending` row and
 * queues a job; nothing in the payment path makes a network call, and a failure
 * downstream can never block a customer at the till.
 */
class FiscalService
{
    public function __construct(protected BusinessDayService $businessDays)
    {
    }

    /** The tenant's profile, if fiscalisation is switched on at all. */
    public function profileFor(Order $order): ?FiscalProfile
    {
        return FiscalProfile::where('is_enabled', true)
            ->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $order->branch_id))
            ->orderByRaw('branch_id IS NULL')
            ->first();
    }

    public function driverFor(FiscalProfile $profile): FiscalDriver
    {
        return match ($profile->provider) {
            'fbr' => app(FbrFiscalDriver::class),
            default => app(NullFiscalDriver::class),
        };
    }

    /**
     * Record the intent to fiscalise a paid order and queue the submission.
     * Idempotent per invoice, so a retried checkout never files twice.
     */
    public function queueFor(Order $order): ?FiscalInvoice
    {
        $invoice = $order->invoice;

        if (! $invoice) {
            return null;
        }

        $existing = FiscalInvoice::where('invoice_id', $invoice->id)->first();

        if ($existing) {
            return $existing;
        }

        $profile = $this->profileFor($order);

        $record = FiscalInvoice::create([
            'branch_id' => $order->branch_id,
            'invoice_id' => $invoice->id,
            'order_id' => $order->id,
            // With no profile the row is filed as skipped: it still appears on
            // the reconciliation report, so "we are not registered" is visible
            // rather than silent.
            'status' => $profile ? FiscalInvoice::STATUS_PENDING : FiscalInvoice::STATUS_SKIPPED,
            'business_date' => $this->businessDays
                ->businessDateFor($order->tenant_id, $order->branch_id)
                ->toDateString(),
            'provider' => $profile?->provider ?? 'none',
        ]);

        if ($profile) {
            SubmitFiscalInvoice::dispatch($record->id, $order->tenant_id);
        }

        return $record;
    }

    /**
     * Submit one pending record. Called from the queued job, never inline.
     * On success the invoice itself is stamped, which is what puts the number
     * and QR onto a reprinted receipt (the fields Phase 3 reserved).
     */
    public function submit(FiscalInvoice $record): FiscalInvoice
    {
        if ($record->status === FiscalInvoice::STATUS_SUBMITTED) {
            return $record;
        }

        $profile = FiscalProfile::where('is_enabled', true)
            ->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $record->branch_id))
            ->orderByRaw('branch_id IS NULL')
            ->first();

        if (! $profile) {
            $record->update(['status' => FiscalInvoice::STATUS_SKIPPED]);

            return $record;
        }

        $record->increment('attempts');

        if ($profile->endpoint && $problem = OutboundUrl::problem($profile->endpoint, config('security.fiscal_allowed_hosts'))) {
            throw new RuntimeException('Fiscal endpoint refused: '.$problem);
        }

        $result =$this->driverFor($profile)->submit($record, $profile);

        $record->update([
            'status' => FiscalInvoice::STATUS_SUBMITTED,
            'fiscal_number' => $result->fiscalNumber,
            'fiscal_qr' => $result->qr,
            'submitted_at' => now(),
            'last_error' => null,
            'response_payload' => $result->response,
        ]);

        // Stamp the invoice so a reprint carries the fiscal block.
        $record->invoice?->update([
            'fiscal_number' => $result->fiscalNumber,
            'fiscal_qr' => $result->qr,
        ]);

        return $record->fresh();
    }

    /**
     * Daily reconciliation: what was sold versus what the authority actually
     * has. Anything not `submitted` is money the tax office cannot see.
     */
    public function reconcile(string $from, string $to): array
    {
        $records = FiscalInvoice::with('order')
            ->whereBetween('business_date', [$from, $to])
            ->get();

        $byStatus = $records->groupBy('status')->map->count();

        return [
            'rows' => $records
                ->groupBy(fn (FiscalInvoice $r) => optional($r->business_date)->toDateString())
                ->map(function ($group, $day) {
                    return [
                        'day' => $day,
                        'invoices' => $group->count(),
                        'submitted' => $group->where('status', FiscalInvoice::STATUS_SUBMITTED)->count(),
                        'pending' => $group->where('status', FiscalInvoice::STATUS_PENDING)->count(),
                        'failed' => $group->where('status', FiscalInvoice::STATUS_FAILED)->count(),
                        'skipped' => $group->where('status', FiscalInvoice::STATUS_SKIPPED)->count(),
                        'sales_total' => (int) $group->sum(fn (FiscalInvoice $r) => (int) ($r->order?->total ?? 0)),
                        'unreported_total' => (int) $group
                            ->where('status', '!=', FiscalInvoice::STATUS_SUBMITTED)
                            ->sum(fn (FiscalInvoice $r) => (int) ($r->order?->total ?? 0)),
                    ];
                })
                ->values()
                ->sortBy('day')
                ->values()
                ->all(),
            'totals' => [
                'invoices' => $records->count(),
                'submitted' => (int) ($byStatus[FiscalInvoice::STATUS_SUBMITTED] ?? 0),
                'pending' => (int) ($byStatus[FiscalInvoice::STATUS_PENDING] ?? 0),
                'failed' => (int) ($byStatus[FiscalInvoice::STATUS_FAILED] ?? 0),
                'skipped' => (int) ($byStatus[FiscalInvoice::STATUS_SKIPPED] ?? 0),
            ],
        ];
    }
}