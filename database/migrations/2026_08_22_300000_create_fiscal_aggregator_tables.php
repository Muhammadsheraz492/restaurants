<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Per-tenant fiscal registration. Credentials are stored encrypted (the
        // model casts them), and `is_enabled` is the switch that decides whether
        // a sale is submitted at all — a restaurant not yet registered simply
        // trades on with the fiscal block left empty on its receipts.
        Schema::create('fiscal_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            // fbr | none  — the driver that talks to the authority.
            $table->string('provider')->default('fbr');
            $table->boolean('is_enabled')->default(false);
            // sandbox | production
            $table->string('environment')->default('sandbox');
            // POS registration number issued by the authority.
            $table->string('pos_id')->nullable();
            // Encrypted at rest by the model's `encrypted:array` cast.
            $table->text('credentials')->nullable();
            $table->string('endpoint')->nullable();
            $table->timestamps();
        });

        // One row per invoice we try to fiscalise. The SALE never waits for it:
        // this is written pending, a queued job submits it, and the receipt is
        // printed either way (req: "sale completes and prints even when the API
        // is down").
        Schema::create('fiscal_invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('invoice_id')->constrained('invoices')->cascadeOnDelete();
            $table->foreignUuid('order_id')->constrained('orders')->cascadeOnDelete();
            // pending | submitted | failed | skipped
            $table->string('status')->default('pending');
            $table->date('business_date')->index();
            // What the authority gave back.
            $table->string('fiscal_number')->nullable();
            $table->text('fiscal_qr')->nullable();
            $table->string('provider')->default('fbr');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('submitted_at')->nullable();
            $table->text('last_error')->nullable();
            // The payload we sent and the response we got, for reconciliation
            // and for arguing with the authority later.
            $table->json('request_payload')->nullable();
            $table->json('response_payload')->nullable();
            $table->timestamps();
        });

        // Delivery aggregators (foodpanda, Careem...). Each gets its own token
        // so an ingestion request identifies both the aggregator and the tenant.
        Schema::create('aggregators', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('name');
            $table->string('code');
            // Hashed; the plaintext is shown once at creation.
            $table->string('api_token')->nullable();
            $table->boolean('is_active')->default(true);
            // Whether their orders should fire to the kitchen automatically.
            $table->boolean('auto_accept')->default(true);
            $table->timestamps();
        });

        // Their SKU -> our variant. Without a mapping an incoming line cannot
        // be priced, costed or deducted from stock, so ingestion rejects it.
        Schema::create('aggregator_skus', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('aggregator_id')->constrained('aggregators')->cascadeOnDelete();
            $table->string('external_sku');
            $table->string('external_name')->nullable();
            $table->foreignId('menu_item_variant_id')->constrained('menu_item_variants')->cascadeOnDelete();
            $table->timestamps();
        });

        Schema::table('orders', function (Blueprint $table) {
            // Which aggregator sent it, and their reference for it — so a
            // duplicate delivery of the same webhook is ignored.
            $table->foreignId('aggregator_id')->nullable()->after('waiter_id')->constrained('aggregators')->nullOnDelete();
            $table->string('external_reference')->nullable()->after('aggregator_id');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignKey('aggregator_id');
            $table->dropColumn('external_reference');
        });

        Schema::dropIfExists('aggregator_skus');
        Schema::dropIfExists('aggregators');
        Schema::dropIfExists('fiscal_invoices');
        Schema::dropIfExists('fiscal_profiles');
    }
};
