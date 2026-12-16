<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Cash rounding
    |--------------------------------------------------------------------------
    | The grand total is rounded to the nearest `rounding_increment` paisa at
    | payment time; the difference is stored as the order's rounding_adjustment
    | and printed as its own line on the receipt. 100 = nearest rupee, 500 =
    | nearest 5 rupees, 0 = no rounding.
    */
    'rounding_increment' => (int) env('POS_ROUNDING_INCREMENT', 100),

    /*
    |--------------------------------------------------------------------------
    | Invoice numbering
    |--------------------------------------------------------------------------
    */
    'invoice_prefix' => env('POS_INVOICE_PREFIX', 'INV-'),
    'invoice_pad' => (int) env('POS_INVOICE_PAD', 6),

    /*
    |--------------------------------------------------------------------------
    | Receipt (80mm)
    |--------------------------------------------------------------------------
    */
    'receipt' => [
        'width' => 48,          // characters per line for an 80mm printer
        'currency' => 'Rs',
        'footer' => env('POS_RECEIPT_FOOTER', 'Thank you!'),
        // The software credit printed in small type under every customer
        // receipt. Set by the vendor, not the restaurant: it is not on the
        // Appearance screen. An empty value prints nothing.
        'credit' => env('POS_RECEIPT_CREDIT', 'Sheraian Limited +923149694668'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Printing
    |--------------------------------------------------------------------------
    | Default network printer target (host:port). Port 9100 is the raw
    | JetDirect/ESC-POS port. Overridable per print job / per branch setting.
    */
    'default_printer' => env('POS_DEFAULT_PRINTER'),
    'printer_port' => (int) env('POS_PRINTER_PORT', 9100),
    'print_timeout' => (int) env('POS_PRINT_TIMEOUT', 5),

    /*
    | Printer driver:
    |   'network' — send ESC/POS to the configured host:port (real hardware).
    |   'null'    — no hardware: print jobs are marked done and logged instead
    |               of failing. Use this on a dev machine or any site running
    |               without a printer, so the queue is not filled with retries.
    |   'auto'    — behave like 'network' when a printer target is configured
    |               and like 'null' when there is none. This is the default, so
    |               a site with no printer works out of the box.
    */
    'printer_driver' => env('POS_PRINTER_DRIVER', 'auto'),

    /*
    |--------------------------------------------------------------------------
    | Kitchen Display (KDS)
    |--------------------------------------------------------------------------
    | Ageing thresholds (seconds since a ticket was fired). Under `warn` a ticket
    | shows calm; past `warn` it turns amber; past `urgent` it turns red so the
    | line notices the slow order.
    */
    'kds' => [
        'warn_seconds' => (int) env('POS_KDS_WARN_SECONDS', 300),
        'urgent_seconds' => (int) env('POS_KDS_URGENT_SECONDS', 600),
    ],
];
