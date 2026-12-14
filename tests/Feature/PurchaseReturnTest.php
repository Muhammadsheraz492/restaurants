<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Branch;
use App\Models\GoodsReceipt;
use App\Models\InventoryItem;
use App\Models\JournalEntry;
use App\Models\PurchaseOrder;
use App\Models\PurchaseReturn;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\SupplierTransaction;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use App\Services\GoodsReceiptService;
use App\Services\LedgerService;
use App\Services\PurchaseOrderService;
use App\Services\PurchaseReturnService;
use App\Services\StockMovementService;
use App\Services\SupplierLedgerService;
use App\Services\SupplierPaymentService;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * Goods going back to a supplier — the mirror of a delivery.
 *
 * These lock the rules the return flow rests on:
 *
 *   1. a return belongs to the SUPPLIER — only what they delivered, drawn
 *      oldest-first (FIFO), priced at each delivery's own cost,
 *   2. a draft moves nothing; confirming is what reverses stock and credits
 *      the supplier, and the books always reconcile afterwards,
 *   3. "available" is capped by what is physically on the shelf — goods that
 *      have been sold cannot be returned, no matter how much was delivered, and
 *   4. returning against a square supplier leaves an advance we hold a claim
 *      on — never a negative payable.
 */
class PurchaseReturnTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $user;

    protected Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Return Test Restaurant',
            'slug' => 'return-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@return.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);

        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
        $this->branch = Branch::where('tenant_id', $this->tenant->id)->firstOrFail();
    }

    public function test_a_draft_holds_intent_only(): void
    {
        $supplier = $this->supplier();
        $receipt = $this->receiveAll($this->confirmed($supplier, 20, 25_000));

        $draft = $this->draft($supplier, $receipt, [[$this->flour()->id, $this->kg()->id, 8]]);

        $this->assertSame(PurchaseReturn::STATUS_DRAFT, $draft->status);
        $this->assertSame(200_000, (int) $draft->total);

        // Nothing has moved: stock, the supplier's position and the books are
        // all untouched.
        $this->assertSame(20_000.0, (float) $this->flour()->fresh()->on_hand_base);
        $this->assertSame(500_000, (int) $supplier->fresh()->current_balance);
        // The delivery wrote its own movements and statement rows, but the
        // draft added none.
        $this->assertSame(0, StockMovement::where('type', StockMovement::TYPE_PURCHASE_RETURN)->count());
        $this->assertSame(0, SupplierTransaction::where('event', SupplierTransaction::EVENT_RETURN)->count());
        $this->assertLedgerReconciles();

        // The delivery is still fully returnable to anyone else — a draft
        // never consumes the cap.
        $this->assertSame(0.0, (float) $receipt->lines[0]->fresh()->returned_quantity_base);
        $this->assertSame(20_000.0, $receipt->lines[0]->fresh()->returnableBase());
    }

    public function test_confirming_moves_stock_at_the_cost_it_arrived_at(): void
    {
        $supplier = $this->supplier();

        // Two deliveries at different prices:
        //   5 kg @ Rs 120  -> 5,000 g @ 12 paisa/g   (the oldest)
        //   6 kg @ Rs 100  -> 6,000 g @ 10 paisa/g
        // Blended to 120,000/11,000 g before anything goes back.
        $this->receiveAll($this->confirmed($supplier, 5, 12_000));
        $this->receiveAll($this->confirmed($supplier, 6, 10_000));

        // Confirming 4 kg draws the OLDEST 4 kg — the Rs 120 delivery — so it
        // leaves at 12 paisa/g, the price that lot actually arrived at.
        $draft = $this->draft($supplier, $this->lastReceipt(), [[$this->flour()->id, $this->kg()->id, 4]]);
        $confirmed = $this->confirm($draft);

        $return = $confirmed['return_'];
        $this->assertSame(PurchaseReturn::STATUS_CONFIRMED, $return->status);
        $this->assertNotNull($return->confirmed_at);

        // 4,000 g leave at 12 paisa/g = 48,000 paisa; 7,000 g stay, value
        // 120,000 - 48,000 = 72,000 paisa.
        $this->assertSame(48_000, (int) $return->total);
        $this->assertSame(7_000.0, (float) $this->flour()->fresh()->on_hand_base);
        $this->assertEqualsWithDelta(10.2857, (float) $this->flour()->fresh()->cost_per_base_unit, 0.001);

        $movement = StockMovement::where('type', StockMovement::TYPE_PURCHASE_RETURN)->firstOrFail();
        $this->assertSame(-4_000.0, (float) $movement->quantity_base);
        $this->assertSame(-48_000, (int) $movement->value);

        $this->assertSame(72_000, (int) $supplier->fresh()->current_balance);
        $this->assertSame(72_000, $this->accountBalance(LedgerService::ACC_INVENTORY));
        $this->assertSame(72_000, $this->accountBalance(LedgerService::ACC_PAYABLES));
        $this->assertLedgerReconciles();
    }

    public function test_a_return_reaches_oldest_deliveries_first(): void
    {
        $supplier = $this->supplier();
        $this->receiveAll($this->confirmed($supplier, 5, 12_000));
        $this->receiveAll($this->confirmed($supplier, 6, 10_000));

        // Return 8 kg: the whole Rs 120 delivery first, then 3 kg of the Rs 100.
        $draft = $this->draft($supplier, $this->lastReceipt(), [[$this->flour()->id, $this->kg()->id, 8]]);
        $draft->load('lines');

        $this->assertSame(2, $draft->lines->count());
        $this->assertSame(90_000, (int) $draft->total);

        $this->confirm($draft);

        $movements = StockMovement::where('type', StockMovement::TYPE_PURCHASE_RETURN)->orderBy('id')->get();
        $this->assertSame(2, $movements->count());
        $this->assertSame(-5_000.0, (float) $movements[0]->quantity_base);
        $this->assertSame(-60_000, (int) $movements[0]->value);
        $this->assertSame(-3_000.0, (float) $movements[1]->quantity_base);
        $this->assertSame(-30_000, (int) $movements[1]->value);

        $this->assertSame(3_000.0, (float) $this->flour()->fresh()->on_hand_base);
        $this->assertSame(30_000, (int) $supplier->fresh()->current_balance);
        $this->assertSame(30_000, $this->accountBalance(LedgerService::ACC_INVENTORY));
        $this->assertLedgerReconciles();
    }

    public function test_only_what_is_still_on_the_shelf_can_be_returned(): void
    {
        $supplier = $this->supplier();
        $receipt = $this->receiveAll($this->confirmed($supplier, 20, 25_000));

        // 8 kg have since been sold/wasted — they are gone and cannot return.
        $this->removeStock(8_000);

        $this->assertSame(12_000.0, (float) $this->flour()->fresh()->on_hand_base);

        $offerings = $this->returns()->returnableItems($supplier->id, $this->branch->id);
        $this->assertCount(1, $offerings);
        $this->assertEqualsWithDelta(12, $offerings[0]['available'], 0.0001);
        $this->assertSame('kg', $offerings[0]['unit']);

        $this->expectExceptionMessage('Only 12 kg of Flour is on the shelf to return.');
        $this->draft($supplier, $receipt, [[$this->flour()->id, $this->kg()->id, 20]]);
    }

    public function test_nothing_can_be_returned_that_this_supplier_never_delivered(): void
    {
        $supplierA = $this->supplier('Supplier A');
        $supplierB = $this->supplier('Supplier B');

        $receiptA = $this->receiveAll($this->confirmed($supplierA, 20, 25_000));
        $this->receiveAll($this->confirmed($supplierB, 15, 20_000));

        // 35 kg on the shelf, but only A's 20 kg may go back to A.
        $offerings = $this->returns()->returnableItems($supplierA->id, $this->branch->id);
        $this->assertCount(1, $offerings);
        $this->assertEqualsWithDelta(20, $offerings[0]['available'], 0.0001);

        $this->expectExceptionMessage('Only 20 kg of Flour can go back to Supplier A.');
        $this->draft($supplierA, $receiptA, [[$this->flour()->id, $this->kg()->id, 25]]);
    }

    public function test_the_same_goods_cannot_go_back_twice(): void
    {
        $supplier = $this->supplier();
        $receipt = $this->receiveAll($this->confirmed($supplier, 20, 25_000));
        $line = $receipt->lines[0];

        $this->confirm($this->draft($supplier, $receipt, [[$this->flour()->id, $this->kg()->id, 8]]));
        $this->assertSame(8_000.0, (float) $line->fresh()->returned_quantity_base);

        // The remaining 12 kg can go back…
        $draft = $this->draft($supplier, $receipt, [[$this->flour()->id, $this->kg()->id, 12]]);
        $this->confirm($draft);
        $this->assertSame(20_000.0, (float) $line->fresh()->returned_quantity_base);
        $this->assertSame(0, (int) $supplier->fresh()->current_balance);

        // …but not the same kg a second time.
        $this->expectExceptionMessage('Nothing from');
        $this->draft($supplier, $receipt, [[$this->flour()->id, $this->kg()->id, 1]]);
    }

    public function test_confirm_rechecks_the_live_shelf_and_clamps_what_shrank(): void
    {
        $supplier = $this->supplier();
        $receipt = $this->receiveAll($this->confirmed($supplier, 20, 25_000));

        // Drafted while 20 kg sat on the shelf…
        $draft = $this->draft($supplier, $receipt, [[$this->flour()->id, $this->kg()->id, 20]]);

        // …but 10 kg left before anyone confirmed.
        $this->removeStock(10_000);

        $confirmed = $this->confirm($draft);

        $this->assertCount(1, $confirmed['capped']);
        $this->assertSame('Flour', $confirmed['capped'][0]['name']);
        $this->assertEqualsWithDelta(10, $confirmed['capped'][0]['to'], 0.0001);

        $return = $confirmed['return_'];
        $this->assertSame(250_000, (int) $return->total);
        $this->assertSame(0.0, (float) $this->flour()->fresh()->on_hand_base);
        $this->assertSame(250_000, (int) $supplier->fresh()->current_balance);
        $this->assertLedgerReconciles();
    }

    public function test_a_draft_whose_stock_is_gone_cannot_be_confirmed(): void
    {
        $supplier = $this->supplier();
        $receipt = $this->receiveAll($this->confirmed($supplier, 20, 25_000));

        $draft = $this->draft($supplier, $receipt, [[$this->flour()->id, $this->kg()->id, 20]]);
        $this->removeStock(20_000);

        $this->expectExceptionMessage('no longer returnable');
        $this->confirm($draft);
    }

    public function test_returning_against_a_square_supplier_creates_an_advance_not_a_negative_payable(): void
    {
        $supplier = $this->supplier();
        $receipt = $this->receiveAll($this->confirmed($supplier, 20, 25_000));

        // Settle in full first, so nothing is owed when the goods come back.
        $this->pay($supplier, 500_000);
        $this->assertSame(0, (int) $supplier->fresh()->current_balance);

        $return = $this->confirm($this->draft($supplier, $receipt, [[$this->flour()->id, $this->kg()->id, 8]]))['return_'];

        // They now hold Rs 2,000 of ours — an asset, not a negative liability.
        $this->assertSame(-200_000, (int) $supplier->fresh()->current_balance);
        $this->assertSame(200_000, $this->accountBalance(LedgerService::ACC_SUPPLIER_ADVANCE));
        $this->assertSame(0, $this->accountBalance(LedgerService::ACC_PAYABLES));
        $this->assertLedgerReconciles();

        // The statement records the return as a DEBIT (the debt went down),
        // tied to the journal posting it produced.
        $row = SupplierTransaction::where('event', SupplierTransaction::EVENT_RETURN)->firstOrFail();
        $this->assertSame(SupplierTransaction::TYPE_DEBIT, $row->type);
        $this->assertSame(200_000, (int) $row->amount);
        $this->assertSame(-200_000, (int) $row->balance_after);
        $this->assertNotNull($row->journal_reference);
        $this->assertSame(
            $return->id,
            (int) JournalEntry::where('source_type', (new PurchaseReturn)->getMorphClass())
                ->where('reference', $row->journal_reference)
                ->value('source_id'),
        );
    }

    public function test_a_return_credits_the_supplier_and_reverses_reclaimable_tax(): void
    {
        $supplier = $this->supplier();
        $receipt = $this->receiveAll($this->confirmed($supplier, 10, 60_000, 17));

        $return = $this->confirm($this->draft($supplier, $receipt, [[$this->flour()->id, $this->kg()->id, 2]]))['return_'];

        $this->assertSame(120_000, (int) $return->subtotal);
        $this->assertSame(20_400, (int) $return->tax_total);
        $this->assertSame(140_400, (int) $return->total);

        $this->assertSame(561_600, (int) $supplier->fresh()->current_balance);
        $this->assertSame(480_000, $this->accountBalance(LedgerService::ACC_INVENTORY));
        $this->assertSame(81_600, $this->accountBalance(LedgerService::ACC_INPUT_TAX));
        $this->assertSame(561_600, $this->accountBalance(LedgerService::ACC_PAYABLES));
        $this->assertLedgerReconciles();
    }

    public function test_only_a_draft_can_be_edited_or_deleted(): void
    {
        $supplier = $this->supplier();
        $receipt = $this->receiveAll($this->confirmed($supplier, 20, 25_000));

        $draft = $this->draft($supplier, $receipt, [[$this->flour()->id, $this->kg()->id, 8]]);

        // Editing replaces the lines.
        $this->returns()->updateDraft($draft, [], [[
            'inventory_item_id' => $this->flour()->id,
            'unit_id' => $this->kg()->id,
            'quantity' => 5,
        ]]);
        $this->assertSame(125_000, (int) $draft->fresh()->total);

        $confirmed = $this->confirm($draft->fresh());

        $this->expectExceptionMessage('Only a draft can be edited');
        $this->returns()->updateDraft($confirmed['return_'], [], []);
    }

    /* ---- Helpers --------------------------------------------------------- */

    protected function returns(): PurchaseReturnService
    {
        return app(PurchaseReturnService::class);
    }

    protected function supplier(string $name = 'Return Supplier'): Supplier
    {
        return Supplier::create([
            'name' => $name,
            'code' => Supplier::nextCode(),
            'payment_terms_days' => 14,
            'is_active' => true,
        ]);
    }

    protected function kg(): Unit
    {
        return Unit::where('code', 'kg')->firstOrFail();
    }

    protected function flour(): InventoryItem
    {
        return InventoryItem::firstOrCreate(
            ['name' => 'Flour'],
            [
                'base_unit_id' => Unit::where('code', 'g')->value('id'),
                'cost_per_base_unit' => 0,
                'on_hand_base' => 0,
                'is_active' => true,
            ],
        );
    }

    /** The most recently posted receipt — for FIFO assertions. */
    protected function lastReceipt(): GoodsReceipt
    {
        return GoodsReceipt::latest('id')->firstOrFail();
    }

    /** A one-line confirmed order for `$quantity` kg at `$unitPrice` paisa. */
    protected function confirmed(Supplier $supplier, float $quantity, int $unitPrice, float $taxRate = 0): PurchaseOrder
    {
        $po = app(PurchaseOrderService::class)->create([
            'supplier_id' => $supplier->id,
            'branch_id' => $this->branch->id,
            'created_by' => $this->user->id,
        ], [[
            'inventory_item_id' => $this->flour()->id,
            'unit_id' => $this->kg()->id,
            'quantity' => $quantity,
            'unit_price' => $unitPrice,
            'tax_rate' => $taxRate,
        ]]);

        return app(PurchaseOrderService::class)->confirm($po, $this->user->id)->load('lines');
    }

    protected function receiveAll(PurchaseOrder $po): GoodsReceipt
    {
        return app(GoodsReceiptService::class)->receive([
            'purchase_order_id' => $po->id,
            'branch_id' => $this->branch->id,
            'created_by' => $this->user->id,
        ], $po->lines->map(fn ($line) => [
            'purchase_order_line_id' => $line->id,
            'quantity' => (float) $line->quantity,
        ])->values()->all());
    }

    /** @param  list<array{0:int, 1:int, 2:float}>  $wants  [item_id, unit_id, quantity] */
    protected function draft(Supplier $supplier, GoodsReceipt $ignoredReceipt, array $wants): PurchaseReturn
    {
        return $this->returns()->createDraft([
            'supplier_id' => $supplier->id,
            'branch_id' => $this->branch->id,
            'created_by' => $this->user->id,
        ], array_map(fn ($w) => [
            'inventory_item_id' => $w[0],
            'unit_id' => $w[1],
            'quantity' => $w[2],
        ], $wants));
    }

    /** @return array{return_: PurchaseReturn, capped: list<array<string, mixed>>} */
    protected function confirm(PurchaseReturn $draft): array
    {
        return $this->returns()->confirm($draft, $this->user->id);
    }

    protected function pay(Supplier $supplier, int $amount): void
    {
        app(SupplierPaymentService::class)->pay([
            'supplier_id' => $supplier->id,
            'branch_id' => $this->branch->id,
            'amount' => $amount,
            'created_by' => $this->user->id,
        ]);
    }

    /** Simulate stock leaving for another reason (sales/wastage), in grams. */
    protected function removeStock(float $baseQty): void
    {
        app(StockMovementService::class)->record(
            $this->flour(),
            StockMovement::TYPE_WASTAGE,
            -$baseQty,
            ['branch_id' => $this->branch->id, 'business_date' => now()->toDateString(), 'created_by' => $this->user->id],
        );
    }

    /** An account's balance in its own direction, in paisa. */
    protected function accountBalance(string $code): int
    {
        $account = Account::where('code', $code)->first();

        if (! $account) {
            return 0;
        }

        $totals = JournalEntry::where('account_id', $account->id)
            ->selectRaw('COALESCE(SUM(debit), 0) AS d, COALESCE(SUM(credit), 0) AS c')
            ->first();

        return $account->signedBalance((int) $totals->d, (int) $totals->c);
    }

    /** The journal balances, and every supplier's position sits in the right control account. */
    protected function assertLedgerReconciles(): void
    {
        $totals = JournalEntry::selectRaw('COALESCE(SUM(debit), 0) AS d, COALESCE(SUM(credit), 0) AS c')->first();
        $this->assertSame((int) $totals->d, (int) $totals->c, 'The journal does not balance.');

        $owed = 0;
        $prepaid = 0;

        Supplier::all()->each(function (Supplier $s) use (&$owed, &$prepaid) {
            $balance = (int) $s->current_balance;
            $owed += max(0, $balance);
            $prepaid += max(0, -$balance);
        });

        $this->assertSame($owed, $this->accountBalance(LedgerService::ACC_PAYABLES), 'Accounts Payable does not match the supplier subledger.');
        $this->assertSame($prepaid, $this->accountBalance(LedgerService::ACC_SUPPLIER_ADVANCE), 'Advance to Supplier does not match the supplier subledger.');
    }
}
