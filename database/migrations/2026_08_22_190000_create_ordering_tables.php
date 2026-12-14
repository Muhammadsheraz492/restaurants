<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Tender types a tenant accepts. `opens_drawer` kicks the cash drawer.
        Schema::create('payment_methods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('name');
            $table->string('code');
            $table->boolean('opens_drawer')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        // Orders. UUID primary key so offline/self-order clients can mint ids.
        Schema::create('orders', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            // Human, per-tenant sequential number (e.g. 1001).
            $table->unsignedBigInteger('order_number');
            // dine_in | takeaway | delivery | self_order
            $table->string('order_type')->default('dine_in')->index();
            // open | completed | voided
            $table->string('status')->default('open')->index();
            // Free-text table label until Phase 7 introduces real tables.
            $table->string('table_label')->nullable();
            $table->string('customer_name')->nullable();
            $table->string('customer_phone')->nullable();
            $table->foreignId('cashier_id')->nullable()->constrained('users')->nullOnDelete();

            // Money totals, integer paisa. Tax is FINALISED at payment, so it is
            // 0 until the order is paid/completed.
            $table->bigInteger('subtotal')->default(0);        // sum of line totals before order discount
            $table->bigInteger('discount_total')->default(0);  // order-level manual discount
            $table->bigInteger('tax_total')->default(0);       // finalised at payment
            $table->bigInteger('rounding_adjustment')->default(0); // +/- to reach a printable total
            $table->bigInteger('total')->default(0);           // grand total actually charged

            // Manager-approved order-level discount context.
            $table->string('discount_type')->nullable();       // amount | percent
            $table->string('discount_reason')->nullable();

            $table->text('notes')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->string('void_reason')->nullable();
            $table->timestamps();
        });

        // Order lines. Every line SNAPSHOTS name, price, tax rate and cost so the
        // bill never changes if the catalogue is edited later.
        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('order_id')->constrained('orders')->cascadeOnDelete();
            // Source references kept for reporting; nullable so a deleted product
            // never breaks the historical line.
            $table->foreignId('menu_item_id')->nullable()->constrained('menu_items')->nullOnDelete();
            $table->foreignId('variant_id')->nullable()->constrained('menu_item_variants')->nullOnDelete();

            $table->string('name');                    // snapshot
            $table->bigInteger('unit_price')->default(0);   // snapshot, paisa (variant base price)
            $table->decimal('tax_rate', 8, 4)->default(0);  // snapshot %
            $table->boolean('tax_inclusive')->default(false); // snapshot: price already includes tax
            $table->bigInteger('unit_cost')->default(0);    // snapshot food cost, paisa
            $table->unsignedInteger('quantity')->default(1);
            $table->bigInteger('line_discount')->default(0);
            // Persisted line total = (unit_price + modifiers + halves) * qty - line_discount.
            $table->bigInteger('line_total')->default(0);
            $table->boolean('is_half_and_half')->default(false);

            $table->text('notes')->nullable();
            $table->boolean('is_voided')->default(false);
            $table->string('void_reason')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->timestamps();
        });

        // Chosen modifiers per line, snapshotted.
        Schema::create('order_item_modifiers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('order_item_id')->constrained('order_items')->cascadeOnDelete();
            $table->foreignId('modifier_id')->nullable()->constrained('modifiers')->nullOnDelete();
            $table->foreignId('modifier_group_id')->nullable()->constrained('modifier_groups')->nullOnDelete();
            $table->string('name');                    // snapshot
            $table->bigInteger('price_delta')->default(0); // snapshot, paisa
            $table->bigInteger('unit_cost')->default(0);   // snapshot modifier food cost, paisa
            $table->unsignedInteger('quantity')->default(1);
            $table->timestamps();
        });

        // Half-and-half selections: two (or more) variant halves at a multiplier.
        Schema::create('order_item_halves', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('order_item_id')->constrained('order_items')->cascadeOnDelete();
            $table->foreignId('variant_id')->nullable()->constrained('menu_item_variants')->nullOnDelete();
            $table->string('name');                    // snapshot, e.g. "Half Pepperoni"
            $table->decimal('multiplier', 4, 2)->default(0.50);
            $table->bigInteger('price')->default(0);       // snapshot variant price, paisa
            $table->bigInteger('unit_cost')->default(0);   // snapshot half recipe cost, paisa
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        // Tenders against an order. Split payments each carry their share of tax.
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('payment_method_id')->nullable()->constrained('payment_methods')->nullOnDelete();
            $table->bigInteger('amount')->default(0);        // paisa
            $table->bigInteger('tax_attributed')->default(0); // this payment's share of tax_total
            $table->bigInteger('tendered')->nullable();      // cash given
            $table->bigInteger('change')->nullable();        // change returned
            $table->string('reference')->nullable();         // card/txn reference
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // Finalised invoice for a completed order. Fiscal fields are reserved for
        // Phase 11 (FBR) and left null here.
        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('invoice_number');
            $table->bigInteger('subtotal')->default(0);
            $table->bigInteger('discount_total')->default(0);
            $table->bigInteger('tax_total')->default(0);
            $table->bigInteger('rounding_adjustment')->default(0);
            $table->bigInteger('total')->default(0);
            // Phase 11 fiscal placeholders.
            $table->string('fiscal_number')->nullable();
            $table->text('fiscal_qr')->nullable();
            $table->timestamp('issued_at')->nullable();
            $table->timestamps();
        });

        // Queued print jobs (ESC/POS to a network printer on port 9100).
        Schema::create('print_jobs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignUuid('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->foreignId('invoice_id')->nullable()->constrained('invoices')->nullOnDelete();
            // receipt | kitchen | report | drawer
            $table->string('type')->default('receipt')->index();
            // host:port, e.g. 192.168.1.50:9100
            $table->string('printer_target')->nullable();
            $table->unsignedSmallInteger('copies')->default(1);
            $table->boolean('open_drawer')->default(false);
            // Rendered ESC/POS bytes are generated by the worker from this payload.
            $table->longText('payload')->nullable();
            // queued | printing | done | failed
            $table->string('status')->default('queued')->index();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->unsignedSmallInteger('max_attempts')->default(3);
            $table->text('last_error')->nullable();
            $table->timestamp('printed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('print_jobs');
        Schema::dropIfExists('invoices');
        Schema::dropIfExists('payments');
        Schema::dropIfExists('order_item_halves');
        Schema::dropIfExists('order_item_modifiers');
        Schema::dropIfExists('order_items');
        Schema::dropIfExists('orders');
        Schema::dropIfExists('payment_methods');
    }
};
