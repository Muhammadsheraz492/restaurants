<?php

namespace Tests\Unit;

use App\Services\Printing\ReceiptLayout;
use Tests\TestCase;

class ReceiptFiscalBlockTest extends TestCase
{
    protected function payload(array $fiscal): array
    {
        return [
            'kind' => 'receipt',
            'header' => ['business' => 'QA Restaurant'],
            'meta' => ['order_number' => 1],
            'items' => [],
            'totals' => [
                'subtotal' => 0,
                'discount' => 0,
                'delivery_fee' => 0,
                'tax' => 0,
                'rounding' => 0,
                'total' => 0,
            ],
            'payments' => [],
            'fiscal' => $fiscal,
            'footer' => 'Thank you',
        ];
    }

    public function test_fiscal_line_is_hidden_when_fiscalisation_is_disabled(): void
    {
        $directives = app(ReceiptLayout::class)->build($this->payload([
            'enabled' => false,
            'number' => null,
            'qr' => null,
        ]));

        $text = collect($directives)->pluck('text')->filter()->implode("\n");
        $this->assertStringNotContainsString('FBR Invoice #', $text);
    }

    public function test_fiscal_line_is_printed_when_fiscalisation_is_enabled(): void
    {
        $directives = app(ReceiptLayout::class)->build($this->payload([
            'enabled' => true,
            'number' => 'FBR-123',
            'qr' => null,
        ]));

        $text = collect($directives)->pluck('text')->filter()->implode("\n");
        $this->assertStringContainsString('FBR Invoice #: FBR-123', $text);
    }
}
