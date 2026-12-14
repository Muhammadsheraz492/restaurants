<?php

namespace App\Jobs;

use App\Models\PrintJob;
use App\Services\Printing\EscposRenderer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Mike42\Escpos\PrintConnectors\NetworkPrintConnector;
use Mike42\Escpos\Printer;
use Throwable;

/**
 * Sends a queued print job to a network ESC/POS printer (raw port 9100). Retries
 * a few times with backoff; a slow or offline printer never blocks the sale
 * because this runs on the queue. Kicks the cash drawer when asked.
 *
 * The receipt LAYOUT is not decided here — it lives in Services\Printing\
 * ReceiptLayout, shared with the on-screen preview so the two cannot drift.
 */
class ProcessPrintJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public array $backoff = [5, 15];

    public function __construct(public int $printJobId)
    {
    }

    public function handle(EscposRenderer $renderer): void
    {
        // Runs without tenant context; the TenantScope is a no-op so this
        // resolves regardless of tenant.
        $job = PrintJob::find($this->printJobId);
        if (! $job || $job->status === PrintJob::STATUS_DONE) {
            return;
        }

        // No hardware? Complete the job instead of failing it. A restaurant
        // running without a printer (or a dev machine) would otherwise fill the
        // log with "No printer target configured" and burn three retries per
        // sale, and the sale itself must never depend on the printer.
        if ($this->printingDisabled($job)) {
            $job->update([
                'status' => PrintJob::STATUS_DONE,
                'printed_at' => now(),
                // Say WHY nothing came out, so the Printing screen can show
                // "completed without printing" rather than a silent success
                // that looks identical to a real print.
                'last_error' => 'No printer configured — completed without printing.',
            ]);

            Log::info('Print job completed without printing — no printer configured.', [
                'print_job_id' => $job->id,
                'kind' => ((array) $job->payload)['kind'] ?? 'receipt',
                'driver' => (string) config('pos.printer_driver', 'auto'),
            ]);

            return;
        }

        $job->update([
            'status' => PrintJob::STATUS_PRINTING,
            'attempts' => $job->attempts + 1,
        ]);

        try {
            $this->send($job, $renderer);
            $job->update([
                'status' => PrintJob::STATUS_DONE,
                'printed_at' => now(),
                'last_error' => null,
            ]);
        } catch (Throwable $e) {
            // Keep it queued for Laravel to retry; failed() marks it terminal.
            $job->update([
                'status' => PrintJob::STATUS_QUEUED,
                'last_error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    public function failed(Throwable $e): void
    {
        PrintJob::find($this->printJobId)?->update([
            'status' => PrintJob::STATUS_FAILED,
            'last_error' => $e->getMessage(),
        ]);
    }

    /**
     * True when this job should be completed without touching hardware:
     * either printing is switched off outright, or the driver is 'auto' and
     * this job has no printer target to send to.
     */
    protected function printingDisabled(PrintJob $job): bool
    {
        $driver = (string) config('pos.printer_driver', 'auto');

        if ($driver === 'null') {
            return true;
        }

        return $driver === 'auto' && trim((string) $job->printer_target) === '';
    }

    protected function send(PrintJob $job, EscposRenderer $renderer): void
    {
        $target = trim((string) $job->printer_target);
        if ($target === '') {
            // Only reachable with driver=network, i.e. hardware was promised.
            throw new \RuntimeException('No printer target configured for this job.');
        }

        [$host, $port] = array_pad(explode(':', $target, 2), 2, (string) config('pos.printer_port', 9100));

        $connector = new NetworkPrintConnector($host, (int) $port);
        $printer = new Printer($connector);

        try {
            for ($copy = 0; $copy < max(1, (int) $job->copies); $copy++) {
                $renderer->render($printer, (array) $job->payload);
            }
            if ($job->open_drawer) {
                $printer->pulse();
            }
        } finally {
            $printer->close();
        }
    }
}
