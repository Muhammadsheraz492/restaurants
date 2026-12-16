<?php

namespace App\Services\Printing;

/**
 * Turns a print-job payload into a backend-neutral list of layout directives.
 *
 * This exists so the on-screen preview and the paper coming out of the printer
 * are produced by ONE piece of code. The ESC/POS layout used to live inside the
 * queued job, which meant a preview could only ever be a second, drifting
 * implementation of the same receipt. Here the layout is decided once and the
 * backends (EscposRenderer, the browser renderer in resources/js/lib/print.js)
 * only decide how to EMIT it.
 *
 * A directive is one of:
 *   ['kind' => 'text', 'text' => string, 'align' => 'left'|'center', 'bold' => bool, 'size' => 1|2]
 *   ['kind' => 'row',  'left' => string, 'right' => string, 'bold' => bool]
 *   ['kind' => 'rule']                     horizontal separator, full width
 *   ['kind' => 'qr',   'data' => string]
 *   ['kind' => 'logo', 'url' => string]
 *   ['kind' => 'feed', 'lines' => int]
 *   ['kind' => 'cut']
 *
 * Every directive from the receipt builder also carries a `section` — which
 * block of the paper it belongs to (header, meta, items, totals, payments,
 * credit, fiscal, footer) — plus optional style hints:
 *
 *   style => 'title' | 'sub' | 'banner' | 'box-title' | 'status'
 *   tone  => 'success' | 'warning' | 'danger'
 *   sub   => a line that describes the item above it (a half, an add-on)
 *
 * The blocky backends (ESC/POS) ignore all of it and print the same lines as
 * before; the browser renderer and the settings preview use it to draw the
 * redesigned receipt — zebra item table, bordered totals box, payment box.
 */
class ReceiptLayout
{
    /**
     * @param  array<string, mixed>  $payload
     * @return array<int, array<string, mixed>>
     */
    public function build(array $payload): array
    {
        return match ($payload['kind'] ?? 'receipt') {
            'report' => $this->report($payload),
            'kitchen' => $this->kitchen($payload),
            default => $this->receipt($payload),
        };
    }

    /** The 80mm customer receipt. */
    protected function receipt(array $p): array
    {
        $header = $p['header'] ?? [];
        $meta = $p['meta'] ?? [];
        $totals = $p['totals'] ?? [];
        $d = [];

        /* ---- Letterhead -------------------------------------------------- */
        // The logo is a directive rather than baked-in HTML so each backend
        // decides what to do with it: the browser prints the image, a plain
        // text renderer ignores it entirely.
        //
        // The letterhead directives carry a `field` naming the setting behind
        // each one. Every backend that prints ignores it; the settings preview
        // uses it to repaint the header from the boxes as they are typed in,
        // without a round trip and without guessing which of several identical
        // `sub` lines is the address and which is a slogan.
        if (! empty($header['logo_url'])) {
            $d[] = $this->tag(['kind' => 'logo', 'url' => (string) $header['logo_url']], 'header', ['field' => 'logo']);
        }
        $d[] = $this->tag($this->text($header['business'] ?? 'Receipt', 'center', true), 'header', ['style' => 'title', 'field' => 'business_name']);
        if (! empty($header['branch'])) {
            $d[] = $this->tag($this->text($header['branch'], 'center'), 'header', ['style' => 'sub', 'field' => 'branch']);
        }
        if (! empty($header['address'])) {
            $d[] = $this->tag($this->text($header['address'], 'center'), 'header', ['style' => 'sub', 'field' => 'address']);
        }
        if (! empty($header['phone'])) {
            $d[] = $this->tag($this->text($header['phone'], 'center'), 'header', ['style' => 'sub', 'field' => 'phone']);
        }
        // Free lines the restaurant configured — an NTN, a slogan, a hotline.
        foreach (($header['lines'] ?? []) as $line) {
            $d[] = $this->tag($this->text((string) $line, 'center'), 'header', ['style' => 'sub', 'field' => 'header_line']);
        }
        if (! empty($p['reprint'])) {
            $d[] = $this->tag($this->text('*** REPRINT ***', 'center', true), 'header', ['style' => 'banner']);
        }
        // The accent rule closes the letterhead, the way the reference design
        // separates the brand block from the body of the bill.
        $d[] = ['kind' => 'rule', 'weight' => 'accent', 'section' => 'header'];

        /* ---- Meta -------------------------------------------------------- */
        if (! empty($meta['invoice_number'])) {
            $d[] = $this->tag($this->row('Invoice', (string) $meta['invoice_number']), 'meta');
        }
        $d[] = $this->tag($this->row('Order #', (string) ($meta['order_number'] ?? '')), 'meta');
        if (! empty($meta['order_type_label'])) {
            $d[] = $this->tag($this->row('Type', (string) $meta['order_type_label']), 'meta');
        }
        if (! empty($meta['table'])) {
            $d[] = $this->tag($this->row('Table', (string) $meta['table']), 'meta');
        }
        if (! empty($meta['customer'])) {
            $d[] = $this->tag($this->row('Customer', (string) $meta['customer']), 'meta');
        }
        // The customer's phone and address are deliberately NOT printed: the
        // guest's name is enough on a receipt, and their contact details do
        // not belong on paper other people can read.
        if (! empty($meta['zone'])) {
            $d[] = $this->tag($this->row('Zone', (string) $meta['zone']), 'meta');
        }
        if (! empty($meta['rider'])) {
            $d[] = $this->tag($this->row('Rider', (string) $meta['rider']), 'meta');
        }
        if (! empty($meta['cashier'])) {
            $d[] = $this->tag($this->row('Cashier', (string) $meta['cashier']), 'meta');
        }
        if (! empty($meta['datetime'])) {
            $d[] = $this->tag($this->row('Date', $this->printedTime((string) $meta['datetime'])), 'meta');
        }
        $d[] = ['kind' => 'rule'];

        /* ---- Items ------------------------------------------------------- */
        // The dish is priced on its own; add-ons follow as their own lines.
        // `own_total_formatted` is absent on older payloads, so fall back to
        // the whole-line figure rather than printing a blank price.
        $n = 0;
        foreach (($p['items'] ?? []) as $item) {
            $qty = (int) ($item['quantity'] ?? 1);
            $n++;
            $price = (string) ($item['own_total_formatted'] ?? $item['line_total_formatted'] ?? '');
            // The table columns of the redesigned paper: what one unit costs
            // and what was taken off this line, each on its own column. Both
            // go over as FORMATTED strings — the browser renderer prints what
            // it is given, so handing it raw paisa put 50,000 in the Price
            // column of a Rs 500.00 dish.
            $unit = (int) ($item['unit_price'] ?? 0);
            $unitFormatted = (string) ($item['unit_price_formatted'] ?? '');
            $lineDisc = (int) ($item['line_discount'] ?? 0);

            $d[] = $this->tag(
                $this->row("{$qty} x ".($item['name'] ?? ''), $price),
                'items',
                [
                    'idx' => $n,
                    'qty' => $qty,
                    'name' => (string) ($item['name'] ?? ''),
                    'price' => $price,
                    'unit' => $unit > 0 ? ($unitFormatted ?: (string) $unit) : null,
                    'discount' => $lineDisc > 0 ? (string) ($item['line_discount_formatted'] ?? $lineDisc) : null,
                ],
            );

            // The two sides of a half-and-half are not products — they describe
            // the one dish above — so they stay indented and unpriced.
            foreach (($item['halves'] ?? []) as $half) {
                $d[] = $this->tag($this->text('   '.($half['name'] ?? '')), 'items', ['sub' => true]);
            }

            // What came in a deal: listed under it, unpriced — the deal's one
            // price above is what the guest paid for all of it.
            foreach (($item['components'] ?? []) as $part) {
                $partQty = (int) ($part['quantity'] ?? 1);
                $d[] = $this->tag(
                    $this->text('   '.($partQty > 1 ? "{$partQty} x " : '').($part['name'] ?? '')),
                    'items',
                    ['sub' => true, 'component' => true],
                );
            }

            // An add-on the guest is paying for reads as its own product line,
            // with its own count and its own money.
            foreach (($item['modifiers'] ?? []) as $mod) {
                $modQty = (int) ($mod['quantity'] ?? 1);
                $modPrice = (string) ($mod['line_total_formatted'] ?? '');
                $d[] = $this->tag(
                    $this->row("{$modQty} x ".($mod['name'] ?? ''), $modPrice),
                    'items',
                    ['sub' => true, 'qty' => $modQty, 'name' => (string) ($mod['name'] ?? ''), 'price' => $modPrice],
                );
            }

            // A discount given on this one line, shown where it was applied
            // rather than silently folded into the price above it.
            if ((int) ($item['line_discount'] ?? 0) > 0) {
                $d[] = $this->tag(
                    $this->row('   Line discount', '-'.($item['line_discount_formatted'] ?? '')),
                    'items',
                    ['sub' => true, 'tone' => 'danger'],
                );
            }
        }

        $d[] = ['kind' => 'rule'];

        /* ---- Totals ------------------------------------------------------ */
        $d[] = $this->tag($this->row('Subtotal', (string) ($totals['subtotal_formatted'] ?? '')), 'totals');
        if ((int) ($totals['discount'] ?? 0) > 0) {
            $d[] = $this->tag($this->row('Discount', '-'.($totals['discount_formatted'] ?? '')), 'totals', ['tone' => 'danger']);
        }
        // The zone's charge on a delivery, shown as the separate line it is
        // rather than hidden inside the total.
        if ((int) ($totals['delivery_fee'] ?? 0) > 0) {
            $d[] = $this->tag($this->row('Delivery fee', (string) ($totals['delivery_fee_formatted'] ?? '')), 'totals');
        }
        // Tax added on top is its own line, like the discount. Tax already
        // inside the prices is labelled as such so the column still adds up.
        //
        // A restaurant that charges no tax prints no tax line: "Tax  Rs 0.00"
        // is a line the customer has to read to learn nothing, and on an 80mm
        // roll every line costs paper.
        if ((int) ($totals['tax_exclusive'] ?? 0) > 0) {
            $d[] = $this->tag($this->row('Tax', (string) ($totals['tax_exclusive_formatted'] ?? '')), 'totals');
        }
        if ((int) ($totals['tax_inclusive'] ?? 0) > 0) {
            $d[] = $this->tag($this->row('Tax (included)', (string) ($totals['tax_inclusive_formatted'] ?? '')), 'totals');
        }

        // Same for rounding, which used to print at zero on every receipt.
        // It is compared against zero rather than tested as positive: rounding
        // DOWN is the common case and would otherwise be the one that hid.
        if ((int) ($totals['rounding'] ?? 0) !== 0) {
            $d[] = $this->tag($this->row('Rounding', (string) ($totals['rounding_formatted'] ?? '')), 'totals');
        }
        $d[] = $this->tag($this->row('TOTAL', (string) ($totals['total_formatted'] ?? ''), true), 'totals', ['emphasis' => true]);

        if (! empty($p['payments'])) {
            $d[] = ['kind' => 'rule'];
            $settlement = $p['settlement'] ?? [];

            // The heading over the tender lines — its tone decides the colour
            // of the payment box on paper: green paid, amber partial, red credit.
            if (! empty($meta['sale_type'])) {
                $saleTone = match (true) {
                    str_contains((string) $meta['sale_type'], 'Credit') => 'danger',
                    str_contains((string) $meta['sale_type'], 'Partial') => 'warning',
                    default => 'success',
                };
                $d[] = $this->tag(
                    $this->text(mb_strtoupper((string) $meta['sale_type']), 'center', true),
                    'payments',
                    ['style' => 'box-title', 'tone' => $saleTone],
                );
            }
            foreach ($p['payments'] as $pay) {
                if (! empty($pay['is_account'])) {
                    continue;
                }
                $d[] = $this->tag($this->row((string) ($pay['method'] ?? 'Payment'), (string) ($pay['amount_formatted'] ?? '')), 'payments');
                if (! empty($pay['reference'])) {
                    $d[] = $this->tag($this->row('   Ref', (string) $pay['reference']), 'payments', ['sub' => true]);
                }
            }

            if ($settlement !== []) {
                if ((int) ($settlement['paid'] ?? 0) > 0) {
                    $d[] = $this->tag($this->row('Total Paid', (string) ($settlement['paid_formatted'] ?? ''), true), 'payments', ['emphasis' => true, 'tone' => 'success']);
                }
                if ((int) ($settlement['received'] ?? 0) > (int) ($settlement['paid'] ?? 0)) {
                    $d[] = $this->tag($this->row('Received', (string) ($settlement['received_formatted'] ?? '')), 'payments');
                }
                if ((int) ($settlement['change'] ?? 0) > 0) {
                    $d[] = $this->tag($this->row('Change', (string) ($settlement['change_formatted'] ?? '')), 'payments');
                }
                if ((int) ($settlement['on_credit'] ?? 0) > 0) {
                    $d[] = $this->tag($this->row('On Credit', (string) ($settlement['on_credit_formatted'] ?? ''), true), 'payments', ['emphasis' => true, 'tone' => 'danger']);
                }
                if ((int) ($settlement['due'] ?? 0) > 0) {
                    $d[] = $this->tag($this->row('Balance Due', (string) ($settlement['due_formatted'] ?? ''), true), 'payments', ['emphasis' => true, 'tone' => 'danger']);
                }
            }
            elseif (($changeTotal = array_sum(array_map(fn ($pay) => (int) ($pay['change'] ?? 0), $p['payments']))) > 0) {
                $d[] = $this->tag($this->row('Change', (string) ($p['payments'][0]['change_formatted'] ?? $changeTotal), true), 'payments', ['emphasis' => true]);
            }

            if (! empty($meta['payment_status'])) {
                $statusTone = match ((string) $meta['payment_status']) {
                    'PAID' => 'success',
                    'PARTIAL' => 'warning',
                    default => 'danger',
                };
                $d[] = $this->tag(
                    $this->text('*** '.$meta['payment_status'].' ***', 'center', true),
                    'payments',
                    ['style' => 'status', 'tone' => $statusTone],
                );
            }
        }
        if (! empty($p['credit'])) {
            $credit = $p['credit'];
            $d[] = ['kind' => 'rule'];
            $d[] = $this->tag($this->row('Previous Balance', (string) ($credit['previous_balance_formatted'] ?? '')), 'credit');
            $d[] = $this->tag($this->row('This Sale Credit', (string) ($credit['this_sale_formatted'] ?? '')), 'credit');
            $d[] = $this->tag($this->row('Total Outstanding', (string) ($credit['outstanding_formatted'] ?? ''), true), 'credit', ['emphasis' => true]);
        }

        /* ---- Fiscal + footer --------------------------------------------- */
        // Fiscal block (Phase 11, FBR): only where fiscal invoicing is on.
        // There the number line prints even before the number arrives, so the
        // paper has a place for it; the QR only once a driver has filled it in.
        $d[] = ['kind' => 'rule'];
        $fiscal = $p['fiscal'] ?? [];
        if (! empty($fiscal['enabled']) || ! empty($fiscal['number'])) {
            $d[] = $this->tag($this->text('FBR Invoice #: '.($fiscal['number'] ?? '____________'), 'center'), 'fiscal', ['style' => 'sub']);
            if (! empty($fiscal['qr'])) {
                $d[] = $this->tag(['kind' => 'qr', 'data' => (string) $fiscal['qr']], 'fiscal');
            }
        }
        // Footer lines, one row each. Payloads queued before footers became a
        // list carry only `footer`, so that is the single line for them.
        $footerLines = array_key_exists('footer_lines', $p)
            ? (array) $p['footer_lines']
            : [(string) ($p['footer'] ?? 'Thank you!')];
        $d[] = $this->tag($this->text('', 'center'), 'footer');
        foreach ($footerLines as $line) {
            if (trim((string) $line) === '') {
                continue;
            }
            $d[] = $this->tag($this->text((string) $line, 'center'), 'footer', ['field' => 'footer']);
        }
        // The software credit, in small type under everything the restaurant
        // wrote. It comes from config, so the Appearance screen cannot edit it.
        $credit = trim((string) config('pos.receipt.credit', ''));
        if ($credit !== '') {
            $d[] = $this->tag($this->text($credit, 'center'), 'footer', ['style' => 'credit', 'field' => 'credit']);
        }
        $d[] = ['kind' => 'feed', 'lines' => 2];
        $d[] = ['kind' => 'cut'];

        return $d;
    }

    /** The kitchen ticket (KOT): big station banner, no prices. */
    protected function kitchen(array $p): array
    {
        $header = $p['header'] ?? [];
        $d = [];

        // The letterhead, kept to the words: a kitchen slip is read at arm's
        // length across a hot pass, and the food has to dominate it. The logo
        // and the address follow the same receipt settings as everywhere else,
        // so a restaurant that does not want them on paper is obeyed here too.
        if (! empty($header['logo_url'])) {
            $d[] = ['kind' => 'logo', 'url' => (string) $header['logo_url']];
        }
        if (! empty($header['business'])) {
            $d[] = $this->text($header['business'], 'center', true);
        }
        if (! empty($header['branch'])) {
            $d[] = $this->text($header['branch'], 'center');
        }
        if (! empty($header['address'])) {
            $d[] = $this->text($header['address'], 'center');
        }
        if (! empty($header['phone'])) {
            $d[] = $this->text($header['phone'], 'center');
        }
        if ($d !== []) {
            $d[] = ['kind' => 'rule'];
        }

        $d[] = $this->text(mb_strtoupper((string) ($p['station'] ?? 'KITCHEN')), 'center', true, 2);
        $d[] = ['kind' => 'rule'];

        foreach (($p['meta'] ?? []) as $row) {
            $d[] = $this->row((string) ($row['label'] ?? ''), (string) ($row['value'] ?? ''));
        }
        $d[] = ['kind' => 'rule'];

        foreach (($p['items'] ?? []) as $item) {
            $qty = (int) ($item['quantity'] ?? 1);
            $d[] = $this->text("{$qty} x ".($item['name'] ?? ''), 'left', true);
            foreach (($item['halves'] ?? []) as $half) {
                $d[] = $this->text('   '.$half);
            }
            foreach (($item['modifiers'] ?? []) as $mod) {
                $d[] = $this->text('   + '.$mod);
            }
            if (! empty($item['notes'])) {
                $d[] = $this->text('   ** '.$item['notes']);
            }
        }

        if (! empty($p['notes'])) {
            $d[] = ['kind' => 'rule'];
            $d[] = $this->text('NOTE: '.$p['notes']);
        }

        $d[] = ['kind' => 'feed', 'lines' => 2];
        $d[] = ['kind' => 'cut'];

        return $d;
    }

    /** An X or Z register report. */
    protected function report(array $p): array
    {
        $header = $p['header'] ?? [];
        $d = [];

        $d[] = $this->text((string) ($header['business'] ?? config('app.name')), 'center', true);
        $d[] = $this->text((string) ($p['title'] ?? 'X-REPORT'), 'center', true);
        $d[] = ['kind' => 'rule'];

        foreach (($p['meta'] ?? []) as $row) {
            $d[] = $this->row((string) ($row['label'] ?? ''), (string) ($row['value'] ?? ''));
        }

        foreach (($p['sections'] ?? []) as $section) {
            $d[] = ['kind' => 'rule'];
            $d[] = $this->text((string) ($section['title'] ?? ''), 'left', true);
            foreach (($section['rows'] ?? []) as $row) {
                $d[] = $this->row(
                    (string) ($row['label'] ?? ''),
                    (string) ($row['value'] ?? ''),
                    ! empty($row['emphasis']),
                );
            }
        }

        $d[] = ['kind' => 'rule'];
        $d[] = $this->text((string) ($p['footer'] ?? ''), 'center');
        $d[] = ['kind' => 'feed', 'lines' => 2];
        $d[] = ['kind' => 'cut'];

        return $d;
    }

    protected function text(string $text, string $align = 'left', bool $bold = false, int $size = 1): array
    {
        return ['kind' => 'text', 'text' => $text, 'align' => $align, 'bold' => $bold, 'size' => $size];
    }

    /**
     * The sale time as the counter reads it: 12-hour with AM/PM, the way the
     * kitchen slip already prints it ("2026-09-23 06:35 PM"). The payload keeps
     * its full timestamp; anything that is not a date prints unchanged.
     */
    protected function printedTime(string $value): string
    {
        try {
            return \Carbon\Carbon::parse($value)->format('Y-m-d h:i A');
        } catch (\Throwable) {
            return $value;
        }
    }

    protected function row(string $left, string $right, bool $bold = false): array
    {
        return ['kind' => 'row', 'left' => $left, 'right' => $right, 'bold' => $bold];
    }

    /**
     * Tag a directive with its section and any style hints. Extra keys ride
     * along harmlessly on the blocky backends, which only read what they know.
     *
     * @param  array<string, mixed>  $directive
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    protected function tag(array $directive, string $section, array $extra = []): array
    {
        return $directive + ['section' => $section] + $extra;
    }
}
