<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Customers become ACCOUNTS, not just phone numbers.
 *
 * Until now a customer was a delivery contact: a phone, a name, a running
 * count of orders. A restaurant that runs corporate tabs, staff accounts or
 * "put it on my bill" regulars needs the other half — a credit limit, an
 * opening balance from the day the books went live, and a statement that
 * reconciles against Accounts Receivable.
 *
 * The shape deliberately mirrors the supplier subledger, because it is the
 * same problem in the opposite direction and one pattern is easier to trust
 * than two.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            // CUS-00001. Nullable because every walk-in phone number already in
            // the table predates this and none of them is an account.
            $table->string('code')->nullable()->after('tenant_id');
            // Regulars / Corporate / Staff — the customer's own grouping, used
            // for filtering and for reading a statement in context.
            $table->string('customer_group')->nullable()->after('email');
            // A corporate tab is invoiced, and an invoice carries an NTN.
            $table->string('tax_number')->nullable()->after('customer_group');
            // How long after a credit sale the money is expected.
            $table->unsignedSmallInteger('payment_terms_days')->default(0)->after('tax_number');
            // NULL means unlimited — the owner's own tab, say. Zero means the
            // customer may not run a tab at all, which is a real answer too.
            $table->bigInteger('credit_limit')->nullable()->after('payment_terms_days');

            // What they owed on the day the books went live, posted once.
            $table->bigInteger('opening_balance')->default(0)->after('credit_limit');
            $table->date('opening_balance_date')->nullable()->after('opening_balance');
            $table->timestamp('opening_balance_posted_at')->nullable()->after('opening_balance_date');
            // Denormalised cache of the subledger's last balance_after. Only
            // CustomerLedgerService writes it.
            $table->bigInteger('current_balance')->default(0)->after('opening_balance_posted_at');

            $table->unique(['tenant_id', 'code']);
            // findOrCreateByPhone() is on the hot path at the till. It also
            // covers the tenant_id foreign key, which is why down() has to put
            // a plain index back before dropping this one.
            $table->index(['tenant_id', 'phone']);
        });

        // A rollback leaves behind the stand-in index down() created for the
        // foreign key; the composite above covers it, so drop the duplicate.
        if (collect(DB::select('SHOW INDEX FROM customers'))->contains(fn ($i) => $i->Key_name === 'customers_tenant_id_index')) {
            DB::statement('ALTER TABLE `customers` DROP INDEX `customers_tenant_id_index`');
        }

        // Money coming IN from a customer — the mirror of supplier_payments.
        // The receipt is the document; what it did to the balance lands in
        // customer_transactions.
        Schema::create('customer_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->string('number');
            $table->date('received_at');
            $table->bigInteger('amount');
            // cash | bank | cheque | card | other
            $table->string('method')->default('cash');
            $table->string('reference')->nullable();
            // Only meaningful for bank/cheque receipts.
            $table->string('bank_name')->nullable();
            $table->string('cheque_number')->nullable();
            $table->date('cheque_date')->nullable();
            $table->string('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'number']);
            $table->index(['tenant_id', 'customer_id']);
            $table->index(['tenant_id', 'received_at']);
        });

        // The customer subledger: every event that moved what they owe us.
        //
        // Direction follows the accounts-RECEIVABLE convention, which is the
        // mirror of the supplier ledger's, because these rows reconcile
        // line-for-line against the debit-normal Accounts Receivable control
        // account in journal_entries:
        //
        //   DEBIT   -> the debt goes UP   (a sale on account, an opening
        //              balance they owed us)
        //   CREDIT  -> the debt goes DOWN (a receipt, a refund, a write-off)
        //
        // balance_after is the running "what they owe" AFTER this row, so a
        // statement printed a month later still shows the balance as it stood
        // at the moment of each event rather than as it stands today.
        Schema::create('customer_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            // Denormalised so a statement can be filtered to one bill without
            // walking the polymorphic source. Orders are UUID-keyed.
            $table->foreignUuid('order_id')->nullable()->constrained('orders')->nullOnDelete();

            // debit | credit
            $table->string('type');
            // sale | payment | opening_balance | refund | write_off |
            // adjustment — what kind of event this was, for the UI and filters.
            $table->string('event')->default('adjustment')->index();
            $table->bigInteger('amount');
            $table->bigInteger('balance_after')->default(0);

            // The document behind the row (Order, CustomerPayment, ...).
            // A string rather than an integer because the sources are not keyed
            // alike: a receipt has an auto-increment id, an order has a UUID.
            $table->string('source_type')->nullable();
            $table->string('source_id')->nullable();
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
            $table->index(['tenant_id', 'customer_id', 'transaction_date'], 'customer_txn_statement_index');
            $table->index(['source_type', 'source_id'], 'customer_txn_source_index');
        });

        $this->seedOnAccountTender();
    }

    /**
     * Give every existing tenant the tender that puts a bill on a tab.
     *
     * Provisioning seeds it for tenants created from here on; without this
     * backfill an established restaurant would have the whole customer
     * ledger and no way at the till to put anything into it.
     */
    protected function seedOnAccountTender(): void
    {
        $existing = DB::table('payment_methods')->where('code', 'account')->pluck('tenant_id')->all();

        $rows = DB::table('tenants')->pluck('id')
            ->reject(fn ($id) => in_array($id, $existing))
            ->map(fn ($id) => [
                'tenant_id' => $id,
                'name' => 'On account',
                'code' => 'account',
                'opens_drawer' => false,
                'is_active' => true,
                'sort_order' => 3,
                'created_at' => now(),
                'updated_at' => now(),
            ])->all();

        if ($rows !== []) {
            DB::table('payment_methods')->insert($rows);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_transactions');
        Schema::dropIfExists('customer_payments');

        Schema::table('customers', function (Blueprint $table) {
            // The tenant_id foreign key leans on whichever index covers that
            // column, and after up() that is the composite one below. Give it
            // its own back first, or MySQL refuses to drop the composite.
            $table->index('tenant_id');
            $table->dropUnique(['tenant_id', 'code']);
            $table->dropIndex(['tenant_id', 'phone']);
            $table->dropColumn([
                'code', 'customer_group', 'tax_number', 'payment_terms_days', 'credit_limit',
                'opening_balance', 'opening_balance_date', 'opening_balance_posted_at', 'current_balance',
            ]);
        });
    }
};
