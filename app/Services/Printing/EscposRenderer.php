<?php

namespace App\Services\Printing;

use Mike42\Escpos\Printer;

/**
 * Emits layout directives as ESC/POS on a live printer. Everything about WHAT
 * goes on the paper lives in ReceiptLayout; this class only knows how to say it
 * in ESC/POS, which is what keeps the on-screen preview honest.
 */
class EscposRenderer
{
    public function __construct(protected ReceiptLayout $layout)
    {
    }

    /** Render a print-job payload to an open printer connection. */
    public function render(Printer $printer, array $payload): void
    {
        $this->emit($printer, $this->layout->build($payload));
    }

    /**
     * @param  array<int, array<string, mixed>>  $directives
     */
    public function emit(Printer $printer, array $directives): void
    {
        $width = (int) config('pos.receipt.width', 48);

        foreach ($directives as $d) {
            switch ($d['kind']) {
                case 'rule':
                    $printer->setJustification(Printer::JUSTIFY_LEFT);
                    $printer->text(str_repeat('-', $width)."\n");
                    break;

                case 'text':
                    $printer->setJustification(
                        ($d['align'] ?? 'left') === 'center' ? Printer::JUSTIFY_CENTER : Printer::JUSTIFY_LEFT
                    );
                    $size = max(1, (int) ($d['size'] ?? 1));
                    if ($size > 1) {
                        $printer->setTextSize($size, $size);
                    }
                    if (! empty($d['bold'])) {
                        $printer->setEmphasis(true);
                    }
                    $printer->text($d['text']."\n");
                    if (! empty($d['bold'])) {
                        $printer->setEmphasis(false);
                    }
                    if ($size > 1) {
                        $printer->setTextSize(1, 1);
                    }
                    break;

                case 'row':
                    $printer->setJustification(Printer::JUSTIFY_LEFT);
                    if (! empty($d['bold'])) {
                        $printer->setEmphasis(true);
                    }
                    $printer->text($this->twoColumn((string) $d['left'], (string) $d['right'], $width));
                    if (! empty($d['bold'])) {
                        $printer->setEmphasis(false);
                    }
                    break;

                case 'qr':
                    $printer->setJustification(Printer::JUSTIFY_CENTER);
                    $printer->qrCode((string) $d['data']);
                    break;

                case 'feed':
                    $printer->feed(max(1, (int) ($d['lines'] ?? 1)));
                    break;

                case 'cut':
                    $printer->cut();
                    break;
            }
        }
    }

    /** Label left, value right-aligned, within `$width`. */
    protected function twoColumn(string $left, string $right, int $width): string
    {
        $space = $width - mb_strlen($left) - mb_strlen($right);
        if ($space < 1) {
            return $left.' '.$right."\n";
        }

        return $left.str_repeat(' ', $space).$right."\n";
    }
}
