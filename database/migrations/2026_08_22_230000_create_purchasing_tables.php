<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Who we buy from. payment_terms_days drives each delivery's due date and
        // the payables-ageing report; current_balance is what we owe them now.
        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('name');
            $table->string('code')->nullable();

            // --- Contact -----------------------------------------------------
            $table->string('contact_name')->nullable();
            $table->string('phone')->nullable();
            $table->string('mobile')->nullable();
            $table->string('email')->nullable();
            $table->string('website')->nullable();
            $table->string('address')->nullable();
            $table->string('city')->nullable();
            $table->string('state')->nullable();
            $table->string('postal_code')->nullable();
            $table->string('country')->nullable();
            $table->string('tax_number')->nullable();
            $table->unsignedSmallInteger('payment_terms_days')->default(0);
            $table->bigInteger('credit_limit')->nullable();

            $table->bigInteger('opening_balance')->default(0);
            $table->date('opening_balance_date')->nullable();
            $table->timestamp('opening_balance_posted_at')->nullable();
            $table->bigInteger('current_balance')->default(0);

            $table->string('bank_name')->nullable();
            $table->string('bank_branch')->nullable();
            $table->string('bank_account_title')->nullable();
            $table->string('bank_account_number')->nullable();
            $table->string('bank_iban')->nullable();

            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'code']);
            $table->index(['tenant_id', 'is_active']);
            $table->index(['tenant_id', 'name']);
        });

        Schema::create('purchase_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('supplier_id')->constrained('suppliers')->cascadeOnDelete();
            $table->string('number');
            $table->string('reference')->nullable();
            $table->string('status')->default('draft')->index();
            $table->date('expected_at')->nullable();
            $table->string('notes')->nullable();
            $table->bigInteger('subtotal')->default(0);
            $table->bigInteger('tax_total')->default(0);
            $table->bigInteger('total')->default(0);

            // Who moved it through the lifecycle, and when.
            $table->timestamp('confirmed_at')->nullable();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancel_reason')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'number']);
            $table->index(['tenant_id', 'supplier_id']);
        });

        // Lines are captured in PURCHASE units (2 bags flour, 24 pcs sprite) and
        // converted to the item's base unit on write, so stock maths stays in
        // one unit per item. unit_price is paisa per purchase unit.
        Schema::create('purchase_order_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('purchase_order_id')->constrained('purchase_orders')->cascadeOnDelete();
            $table->foreignId('inventory_item_id')->constrained('inventory_items')->cascadeOnDelete();
            $table->foreignId('unit_id')->constrained('units')->cascadeOnDelete();
            $table->decimal('quantity', 16, 4);
            $table->decimal('quantity_base', 16, 4);
            $table->bigInteger('unit_price')->default(0);
            // Net of tax.
            $table->bigInteger('line_total')->default(0);
            // Sales tax per line rather than per order, so an order can mix
            // zero-rated produce with standard-rated packaging.
            $table->decimal('tax_rate', 5, 2)->default(0);
            $table->bigInteger('tax_amount')->default(0);
            // Running total of what has been received against this line, in base
            // units - drives the PO's partially_received / received status and
            // caps how much more may be received.
            $table->decimal('received_quantity_base', 16, 4)->default(0);
            $table->timestamps();
        });

        // Goods physically arrived, always against an order. THIS is what moves
        // stock (positive `purchase` movements), recalculates weighted-average
        // cost, and raises what the supplier is owed — buying is always on
        // credit, settled later through supplier_payments.
        Schema::create('goods_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('supplier_id')->constrained('suppliers')->cascadeOnDelete();
            // Required: nothing is received that was not ordered, which is what
            // makes "you cannot receive more than you ordered" enforceable.
            $table->foreignId('purchase_order_id')->constrained('purchase_orders')->cascadeOnDelete();
            $table->string('number');
            // The supplier's delivery note / invoice number.
            $table->string('reference')->nullable();
            $table->date('received_at');
            $table->date('business_date')->nullable()->index();
            $table->string('notes')->nullable();
            // Net, tax, and the gross the supplier is owed for this delivery.
            $table->bigInteger('subtotal')->default(0);
            $table->bigInteger('tax_total')->default(0);
            $table->bigInteger('total')->default(0);
            // Derived from the supplier's payment terms at receipt, since there
            // is no invoice document to carry a due date.
            $table->date('due_date')->nullable()->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'number']);
            $table->index(['tenant_id', 'supplier_id']);
        });

        Schema::create('goods_receipt_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('goods_receipt_id')->constrained('goods_receipts')->cascadeOnDelete();
            // Required too: every received line answers to an ordered line.
            $table->foreignId('purchase_order_line_id')->constrained('purchase_order_lines')->cascadeOnDelete();
            $table->foreignId('inventory_item_id')->constrained('inventory_items')->cascadeOnDelete();
            $table->foreignId('unit_id')->constrained('units')->cascadeOnDelete();
            $table->decimal('quantity', 16, 4);
            $table->decimal('quantity_base', 16, 4);
            // Paisa per purchase unit, as ordered.
            $table->bigInteger('unit_price')->default(0);
            $table->bigInteger('line_total')->default(0);
            $table->decimal('tax_rate', 5, 2)->default(0);
            $table->bigInteger('tax_amount')->default(0);
            // Paisa per BASE unit - the figure that feeds the weighted-average
            // cost recalc and the supplier price-drift report. Net of tax:
            // reclaimable sales tax is not part of what the stock cost.
            $table->decimal('unit_cost_base', 14, 4)->default(0);
            // How much of this delivery has gone back to the supplier. Caps a
            // return the same way received_quantity_base caps a receipt.
            $table->decimal('returned_quantity_base', 16, 4)->default(0);
            $table->timestamps();
        });

        // Goods going BACK to a supplier: short-dated, damaged, or simply not
        // what was ordered.
        //
        // A return is the mirror of a receipt — stock leaves, and what the
        // supplier is owed comes down. It belongs to the SUPPLIER (not to one
        // delivery): the operator picks a supplier and returns any of its
        // items that are still on the shelf, and the service draws the
        // quantities out of the actual deliveries oldest-first (FIFO), because
        // the price and tax rate goods arrived at are what they must go back
        // out at. Returning against nothing would let someone credit
        // themselves at a price the supplier never charged.
        //
        // Lifecycle: draft -> confirmed. A draft holds intent only — nothing
        // has moved; confirming reverses the stock (at each delivery's own
        // cost), credits the supplier's balance and posts the journal entry.
        Schema::create('purchase_returns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('supplier_id')->constrained('suppliers')->cascadeOnDelete();
            $table->string('number');
            $table->date('returned_at');
            $table->date('business_date')->nullable()->index();
            // draft | confirmed
            $table->string('status')->default('draft')->index();
            // damaged | expired | wrong_item | short_delivery | quality | other
            $table->string('reason')->default('other')->index();
            $table->string('notes')->nullable();
            $table->bigInteger('subtotal')->default(0);
            $table->bigInteger('tax_total')->default(0);
            $table->bigInteger('total')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'number']);
            $table->index(['tenant_id', 'supplier_id']);
        });

        Schema::create('purchase_return_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('purchase_return_id')->constrained('purchase_returns')->cascadeOnDelete();
            // Which delivered line is going back. Required: it carries the
            // price, the tax rate and the cost the stock came in at.
            $table->foreignId('goods_receipt_line_id')->constrained('goods_receipt_lines')->cascadeOnDelete();
            $table->foreignId('inventory_item_id')->constrained('inventory_items')->cascadeOnDelete();
            $table->foreignId('unit_id')->constrained('units')->cascadeOnDelete();
            $table->decimal('quantity', 16, 4);
            $table->decimal('quantity_base', 16, 4);
            $table->bigInteger('unit_price')->default(0);
            $table->bigInteger('line_total')->default(0);
            $table->decimal('tax_rate', 5, 2)->default(0);
            $table->bigInteger('tax_amount')->default(0);
            // The cost the stock came in at, so it leaves at the same value.
            $table->decimal('unit_cost_base', 14, 4)->default(0);
            $table->timestamps();
        });


        // Money out to a supplier.
        //
        // Every payment is made against the supplier's running balance rather
        // than against a named invoice — buying is always on credit here, so a
        // supplier's position is one number, and settling it is one act. The
        // payment lands in supplier_transactions, which is the record of what
        // they are owed.
        Schema::create('supplier_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('supplier_id')->constrained('suppliers')->cascadeOnDelete();
            $table->string('number');
            $table->date('paid_at');
            $table->bigInteger('amount');
            // cash | bank | cheque | other
            $table->string('method')->default('cash');
            $table->string('reference')->nullable();
            // Only meaningful for bank/cheque payments.
            $table->string('bank_name')->nullable();
            $table->string('cheque_number')->nullable();
            $table->date('cheque_date')->nullable();
            $table->string('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'number']);
            $table->index(['tenant_id', 'supplier_id']);
            $table->index(['tenant_id', 'paid_at']);
        });

        // The supplier subledger: every event that moved what we owe, in order.
        //
        // Direction follows the accounts-payable convention rather than a
        // wallet's, because these rows reconcile line-for-line against the
        // Accounts Payable control account in journal_entries:
        //
        //   CREDIT  -> the debt goes UP   (goods received, an opening
        //              balance)
        //   DEBIT   -> the debt goes DOWN (a payment, a purchase return, a
        //              credit note)
        //
        // balance_after is the running "what we owe" AFTER this row, so a
        // statement never has to re-add the whole history to print a balance.
        Schema::create('supplier_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('supplier_id')->constrained('suppliers')->cascadeOnDelete();
            // Handy denormalisation so a supplier's ledger can be filtered to
            // one order without walking the polymorphic source.
            $table->foreignId('purchase_order_id')->nullable()->constrained('purchase_orders')->nullOnDelete();

            // debit | credit
            $table->string('type');
            // goods_receipt | payment | opening_balance | return |
            // adjustment — what kind of event this was, for the UI and filters.
            $table->string('event')->default('adjustment')->index();
            $table->bigInteger('amount');
            $table->bigInteger('balance_after')->default(0);

            // The document behind the row (GoodsReceipt, SupplierPayment, ...).
            $table->string('source_type')->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            // Document number, shown in the statement.
            $table->string('reference')->nullable();
            // The `reference` of the matching journal posting, so a row in the
            // subledger can be traced to the double entry it produced.
            $table->string('journal_reference')->nullable();

            $table->date('transaction_date');
            $table->string('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // Named explicitly — the generated name blows past MySQL's 64-char
            // identifier limit.
            $table->index(['tenant_id', 'supplier_id', 'transaction_date'], 'supplier_txn_statement_index');
            $table->index(['source_type', 'source_id'], 'supplier_txn_source_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_transactions');
        Schema::dropIfExists('supplier_payments');
        Schema::dropIfExists('purchase_return_lines');
        Schema::dropIfExists('purchase_returns');
        Schema::dropIfExists('goods_receipt_lines');
        Schema::dropIfExists('goods_receipts');
        Schema::dropIfExists('purchase_order_lines');
        Schema::dropIfExists('purchase_orders');
        Schema::dropIfExists('suppliers');
    }
};