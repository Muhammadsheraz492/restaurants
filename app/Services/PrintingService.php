<?php

namespace App\Services;

use App\Jobs\ProcessPrintJob;
use App\Models\KitchenTicket;
use App\Models\Order;
use App\Models\PrintJob;
use App\Models\RegisterSession;
use App\Services\Printing\ReceiptLayout;

/**
 * Receipts print from the till's BROWSER (see receiptDirectives) because the app
 * is deployed on a VPS and cannot reach a printer on the restaurant's LAN.
 *
 * What remains here is the server-side ESC/POS queue, still used for kitchen
 * tickets and X/Z register reports. Those have the same reachability problem on
 * a VPS and are only reached when a station or the config names a printer the
 * server can actually open a socket to.
 */
class PrintingService
{
    public function __construct(protected ReceiptRenderer $renderer)
    {
    }

    /**
     * The receipt as layout directives for the BROWSER to print.
     *
     * The app is deployed on a VPS, so the server cannot reach a printer sitting
     * on the restaurant's LAN — receipts are printed from the till's own browser
     * instead, through Chrome's print dialog, using whatever printer that PC has
     * installed. The directives come from the same ReceiptLayout that drives
     * ESC/POS, so the browser is a second RENDERER of one layout rather than a
     * second copy of it.
     *
     * @return array<int, array<string, mixed>>
     */
    public function receiptDirectives(Order $order, bool $reprint = false): array
    {
        $payload = $this->renderer->forOrder($order);
        if ($reprint) {
            $payload['reprint'] = true;
        }

        return app(ReceiptLayout::class)->build($payload);
    }

    /**
     * Queue an X/Z register report to the printer. `$summary` comes from
     * RegisterSessionService::summary(); the Z-report is printed at close.
     *
     * @param  array<string, mixed>  $summary
     */
    public function queueReport(RegisterSession $session, array $summary, ?string $target = null): PrintJob
    {
        $job = PrintJob::create([
            'tenant_id' => $session->tenant_id,
            'branch_id' => $session->branch_id,
            'order_id' => null,
            'invoice_id' => null,
            'type' => PrintJob::TYPE_REPORT,
            'printer_target' => $this->resolveTarget($target),
            'copies' => 1,
            'open_drawer' => false,
            'payload' => $this->renderer->forRegisterReport($session, $summary),
            'status' => PrintJob::STATUS_QUEUED,
        ]);

        ProcessPrintJob::dispatch($job->id);

        return $job;
    }

    /**
     * Queue a kitchen ticket (KOT) to its station's printer. Returns null when
     * the station has no printer target — KOT printing is optional per station.
     */
    public function queueKitchenTicket(KitchenTicket $ticket): ?PrintJob
    {
        $ticket->loadMissing('station');
        $target = $ticket->station?->printer_target;
        if (! $target) {
            return null;
        }

        $job = PrintJob::create([
            'tenant_id' => $ticket->tenant_id,
            'branch_id' => $ticket->branch_id,
            'order_id' => $ticket->order_id,
            'invoice_id' => null,
            'type' => PrintJob::TYPE_KITCHEN,
            'printer_target' => $target,
            'copies' => 1,
            'open_drawer' => false,
            'payload' => $this->renderer->forKitchenTicket($ticket),
            'status' => PrintJob::STATUS_QUEUED,
        ]);

        ProcessPrintJob::dispatch($job->id);

        return $job;
    }

    protected function resolveTarget(?string $target): ?string
    {
        return $target ?: config('pos.default_printer');
    }
}
