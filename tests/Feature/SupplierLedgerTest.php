<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Branch;
use App\Models\InventoryItem;
use App\Models\JournalEntry;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\SupplierTransaction;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use App\Services\GoodsReceiptService;
use App\Services\LedgerService;
use App\Services\PurchaseOrderService;
use App\Services\SupplierLedgerService;
use App\Services\SupplierPaymentService;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * The purchasing money trail: draft -> confirmed -> received -> paid.
 *
 * These lock the rules the whole flow rests on:
 *
 *   1. an order must be confirmed before stock can be received against it,
 *   2. you cannot receive more than you ordered,
 *   3. every posting balances, and
 *   4. what the supplier subledger says is owed (or prepaid) is exactly what
 *      the Accounts Payable and Advance to Supplier control accounts say.
 *
 * If the last one breaks, a supplier statement and the balance sheet start
 * telling different stories — the failure nobody notices until a supplier rings
 * up about an invoice.
 */
class SupplierLedgerTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $user;

    protected Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Ledger Test Restaurant',
            'slug' => 'ledger-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@ledger.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);

        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
        $this->branch = Branch::where('tenant_id', $this->tenant->id)->firstOrFail();
    }

    public function test_provisioning_seeds_the_restaurant_chart_of_accounts(): void
    {
        $this->assertGreaterThan(50, Account::count());

        $payables = Account::where('code', LedgerService::ACC_PAYABLES)->firstOrFail();
        $this->assertSame('accounts_payable', $payables->subtype);
        $this->assertSame(Account::BALANCE_CREDIT, $payables->normal_balance);

        $advance = Account::where('code', LedgerService::ACC_SUPPLIER_ADVANCE)->firstOrFail();
        $this->assertSame(Account::TYPE_ASSET, $advance->type);

        // Headers group; they are never posted to.
        $this->assertTrue(Account::where('code', '1000')->firstOrFail()->is_header);
        $this->assertFalse($payables->is_header);
    }

    public function test_an_order_must_be_confirmed_before_stock_can_be_received(): void
    {
        $po = $this->order($this->supplier(), 20, 25_000);

        $this->assertSame(PurchaseOrder::STATUS_DRAFT, $po->status);
        $this->assertFalse($po->canReceive());

        $this->expectExceptionMessage('Confirm this order');
        $this->receive($po, [$po->lines[0]->id => 5]);
    }

    public function test_receiving_cannot_exceed_what_was_ordered(): void
    {
        $po = $this->confirmed($this->supplier(), 20, 25_000);

        $this->expectExceptionMessage('only 20 kg is still outstanding');
        $this->receive($po, [$po->lines[0]->id => 25]);
    }

    public function test_receiving_cannot_exceed_what_is_left_after_a_part_delivery(): void
    {
        $po = $this->confirmed($this->supplier(), 20, 25_000);

        $this->receive($po, [$po->lines[0]->id => 12]);
        $po->refresh()->load('lines');

        $this->assertSame(PurchaseOrder::STATUS_PARTIALLY_RECEIVED, $po->status);
        $this->assertEqualsWithDelta(8, $po->lines[0]->remaining(), 0.0001);

        // 9 is more than the 8 still outstanding, even though 20 were ordered.
        $this->expectExceptionMessage('only 8 kg is still outstanding');
        $this->receive($po, [$po->lines[0]->id => 9]);
    }

    public function test_an_order_walks_from_confirmed_through_partial_to_received(): void
    {
        $supplier = $this->supplier();
        $po = $this->confirmed($supplier, 20, 25_000);

        $this->receive($po, [$po->lines[0]->id => 12]);
        $po->refresh()->load('lines');
        $this->assertSame(PurchaseOrder::STATUS_PARTIALLY_RECEIVED, $po->status);
        $this->assertSame(60, $po->receivedPercent());

        $this->receive($po, [$po->lines[0]->id => 8]);
        $po->refresh()->load('lines');
        $this->assertSame(PurchaseOrder::STATUS_RECEIVED, $po->status);
        $this->assertSame(100, $po->receivedPercent());
        $this->assertFalse($po->canReceive());

        // Every delivery is on credit, so the whole order is now owed.
        $this->assertSame(5_000_00, (int) $supplier->fresh()->current_balance);
        $this->assertLedgerReconciles();
    }

    public function test_sales_tax_is_split_out_rather_than_capitalised_into_stock(): void
    {
        $supplier = $this->supplier();
        // 10 kg @ Rs 600 + 17% = Rs 6,000 net, Rs 1,020 tax, Rs 7,020 owed.
        $po = $this->confirmed($supplier, 10, 60_000, 17);

        $this->receive($po, [$po->lines[0]->id => 10]);

        $this->assertSame(702_000, (int) $supplier->fresh()->current_balance);
        // Stock is worth the NET — reclaimable tax is not part of its cost, or
        // food-cost percentage would be overstated on every purchase.
        $this->assertSame(600_000, $this->accountBalance(LedgerService::ACC_INVENTORY));
        $this->assertSame(102_000, $this->accountBalance(LedgerService::ACC_INPUT_TAX));
        $this->assertSame(702_000, $this->accountBalance(LedgerService::ACC_PAYABLES));

        $this->assertLedgerReconciles();
    }

    public function test_receiving_can_use_the_actual_delivery_cost_instead_of_the_ordered_cost(): void
    {
        $supplier = $this->supplier();
        $po = $this->confirmed($supplier, 10, 60_000);

        $receipt = app(GoodsReceiptService::class)->receive([
            'purchase_order_id' => $po->id,
            'branch_id' => $this->branch->id,
            'created_by' => $this->user->id,
        ], [[
            'purchase_order_line_id' => $po->lines[0]->id,
            'quantity' => 10,
            'unit_price' => 70_000,
        ]]);

        $line = $receipt->lines->first();

        $this->assertSame(70_000, (int) $line->unit_price);
        $this->assertSame(700_000, (int) $line->line_total);
        $this->assertSame(700_000, (int) $supplier->fresh()->current_balance);
        $this->assertLedgerReconciles();
    }

    public function test_goods_receipt_api_persists_the_submitted_delivery_cost(): void
    {
        $po = $this->confirmed($this->supplier(), 10, 60_000);

        $response = $this->actingAs($this->user, 'user')->postJson('/api/v1/purchasing/goods-receipts', [
            'purchase_order_id' => $po->id,
            'received_at' => '2026-10-12',
            'lines' => [[
                'purchase_order_line_id' => $po->lines[0]->id,
                'quantity' => 10,
                'unit_price' => 70_000,
            ]],
        ])->assertCreated();

        $this->assertSame(70_000, $response->json('data.lines.0.unit_price'));
        $this->assertSame(700_000, $response->json('data.lines.0.line_total'));

        $this->actingAs($this->user, 'user')
            ->getJson("/api/v1/purchasing/purchase-orders/{$po->id}")
            ->assertOk()
            ->assertJsonPath('data.lines.0.unit_price', 70_000)
            ->assertJsonPath('data.lines.0.ordered_unit_price', 60_000)
            ->assertJsonPath('data.current_total', 700_000);

        $index = $this->actingAs($this->user, 'user')
            ->getJson('/api/v1/purchasing/purchase-orders')
            ->assertOk()
            ->json();

        $this->assertSame(700_000, $index['meta']['kpis']['value']);
        $this->assertSame(700_000, collect($index['data'])->firstWhere('id', $po->id)['current_total']);
    }

    public function test_paying_more_than_is_owed_is_held_as_an_advance_not_a_negative_payable(): void
    {
        $supplier = $this->supplier();

        // Pay Rs 10,000 before they have delivered anything.
        $this->pay($supplier, 1_000_000);

        $this->assertSame(-1_000_000, (int) $supplier->fresh()->current_balance);
        $this->assertSame(1_000_000, $this->accountBalance(LedgerService::ACC_SUPPLIER_ADVANCE));
        // The crucial part: no negative liability.
        $this->assertSame(0, $this->accountBalance(LedgerService::ACC_PAYABLES));

        // A Rs 6,000 delivery eats into the advance rather than raising a debt.
        $po = $this->confirmed($supplier, 30, 20_000);
        $this->receive($po, [$po->lines[0]->id => 30]);

        $this->assertSame(-400_000, (int) $supplier->fresh()->current_balance);
        $this->assertSame(400_000, $this->accountBalance(LedgerService::ACC_SUPPLIER_ADVANCE));
        $this->assertSame(0, $this->accountBalance(LedgerService::ACC_PAYABLES));

        // A Rs 9,000 delivery uses the rest and tips them into being owed.
        $po2 = $this->confirmed($supplier, 45, 20_000);
        $this->receive($po2, [$po2->lines[0]->id => 45]);

        $this->assertSame(500_000, (int) $supplier->fresh()->current_balance);
        $this->assertSame(0, $this->accountBalance(LedgerService::ACC_SUPPLIER_ADVANCE));
        $this->assertSame(500_000, $this->accountBalance(LedgerService::ACC_PAYABLES));

        $this->assertLedgerReconciles();
    }

    public function test_an_opening_balance_posts_once_and_only_once(): void
    {
        $supplier = $this->supplier(['opening_balance' => 1_500_000, 'opening_balance_date' => '2026-01-31']);

        app(SupplierPaymentService::class)->postOpeningBalance($supplier, $this->user->id);
        // Saving the record again must not double the debt.
        app(SupplierPaymentService::class)->postOpeningBalance($supplier->fresh(), $this->user->id);

        $this->assertSame(1_500_000, (int) $supplier->fresh()->current_balance);
        $this->assertSame(1, $supplier->transactions()->where('event', 'opening_balance')->count());
        $this->assertLedgerReconciles();
    }

    public function test_a_supplier_payment_can_only_be_reversed_once(): void
    {
        $supplier = $this->supplier();
        $payment = app(SupplierPaymentService::class)->pay([
            'supplier_id' => $supplier->id,
            'branch_id' => $this->branch->id,
            'amount' => 100_00,
            'created_by' => $this->user->id,
        ]);

        app(SupplierPaymentService::class)->reverse($payment, $this->user->id, 'Cheque bounced');

        $this->assertNotNull($payment->fresh()->reversed_at);
        $this->assertSame(0, (int) $supplier->fresh()->current_balance);

        try {
            app(SupplierPaymentService::class)->reverse($payment, $this->user->id, 'Duplicate reversal');
            $this->fail('A supplier payment can only be reversed once.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('already been reversed', $e->getMessage());
        }

        $this->assertSame(1, SupplierTransaction::where('source_type', $payment->getMorphClass())
            ->where('source_id', $payment->id)
            ->where('event', SupplierTransaction::EVENT_ADJUSTMENT)
            ->count());
        $this->assertLedgerReconciles();
    }

    public function test_a_statement_reports_a_running_balance_and_reconciles_to_the_subledger(): void
    {
        $supplier = $this->supplier();
        $po = $this->confirmed($supplier, 10, 250_000);

        $this->receive($po, [$po->lines[0]->id => 10]);
        $this->pay($supplier, 1_000_000);

        $statement = app(SupplierLedgerService::class)->statement($supplier);

        // With no start date the statement opens at zero, not at the closing
        // balance — the running total would otherwise come out doubled.
        $this->assertSame(0, $statement['opening']);
        $this->assertSame(1_500_000, $statement['closing']);
        $this->assertSame(2_500_000, $statement['rows'][0]->getAttribute('running_balance'));
        $this->assertSame(1_500_000, $statement['rows'][1]->getAttribute('running_balance'));

        $this->assertSame(
            (int) $supplier->fresh()->current_balance,
            app(SupplierLedgerService::class)->balance($supplier),
        );
    }

    /* ---- Helpers --------------------------------------------------------- */

    protected function supplier(array $attributes = []): Supplier
    {
        return Supplier::create($attributes + [
            'name' => 'Test Supplier',
            'code' => Supplier::nextCode(),
            'payment_terms_days' => 14,
            'is_active' => true,
        ]);
    }

    /** A one-line draft order for `$quantity` kg at `$unitPrice` paisa. */
    protected function order(Supplier $supplier, float $quantity, int $unitPrice, float $taxRate = 0): PurchaseOrder
    {
        $kg = Unit::where('code', 'kg')->firstOrFail();

        $item = InventoryItem::firstOrCreate(
            ['name' => 'Flour'],
            [
                'base_unit_id' => Unit::where('code', 'g')->value('id'),
                'cost_per_base_unit' => 0,
                'on_hand_base' => 0,
                'is_active' => true,
            ],
        );

        return app(PurchaseOrderService::class)->create([
            'supplier_id' => $supplier->id,
            'branch_id' => $this->branch->id,
            'created_by' => $this->user->id,
        ], [[
            'inventory_item_id' => $item->id,
            'unit_id' => $kg->id,
            'quantity' => $quantity,
            'unit_price' => $unitPrice,
            'tax_rate' => $taxRate,
        ]]);
    }

    protected function confirmed(Supplier $supplier, float $quantity, int $unitPrice, float $taxRate = 0): PurchaseOrder
    {
        $po = $this->order($supplier, $quantity, $unitPrice, $taxRate);

        return app(PurchaseOrderService::class)->confirm($po, $this->user->id)->load('lines');
    }

    /** @param  array<int, float>  $lines  purchase_order_line_id => quantity */
    protected function receive(PurchaseOrder $po, array $lines)
    {
        return app(GoodsReceiptService::class)->receive([
            'purchase_order_id' => $po->id,
            'branch_id' => $this->branch->id,
            'created_by' => $this->user->id,
        ], collect($lines)->map(fn ($qty, $lineId) => [
            'purchase_order_line_id' => $lineId,
            'quantity' => $qty,
        ])->values()->all());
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

    /**
     * The journal balances, and every supplier's position is sitting in the
     * right control account.
     */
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
