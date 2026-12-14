<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Phone is the key: at the till the cashier types a number and expects
        // the customer, their addresses and their history to appear.
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('phone');
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('notes')->nullable();
            $table->boolean('is_active')->default(true);
            // Denormalised history, kept current at checkout so the till and the
            // repeat-customer report never have to aggregate orders on the fly.
            $table->unsignedInteger('orders_count')->default(0);
            $table->bigInteger('total_spend')->default(0);
            $table->timestamp('first_order_at')->nullable();
            $table->timestamp('last_order_at')->nullable();
            $table->timestamps();
        });

        Schema::create('customer_addresses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->foreignId('delivery_zone_id')->nullable();
            $table->string('label')->nullable();          // Home, Office
            $table->string('line1');
            $table->string('line2')->nullable();
            $table->string('area')->nullable();
            $table->string('city')->nullable();
            $table->string('directions')->nullable();     // "yellow gate, 2nd floor"
            $table->boolean('is_default')->default(false);
            $table->timestamps();
        });

        // Where we deliver, what it costs, and how long it should take —
        // eta_minutes is the promise the delivery-time report is judged against.
        Schema::create('delivery_zones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('name');
            $table->string('code')->nullable();
            $table->bigInteger('delivery_fee')->default(0);
            $table->bigInteger('min_order')->default(0);
            $table->unsignedSmallInteger('eta_minutes')->default(45);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        // One wallet per customer. Points are INTEGERS — never fractional money.
        Schema::create('loyalty_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->integer('points_balance')->default(0);
            $table->integer('lifetime_points')->default(0);
            $table->timestamps();
        });

        // Append-only points ledger: earn, redeem, expire, manual adjust. The
        // balance on the account is the running total of these rows.
        Schema::create('loyalty_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('loyalty_account_id')->constrained('loyalty_accounts')->cascadeOnDelete();
            $table->foreignUuid('order_id')->nullable()->constrained('orders')->nullOnDelete();
            // earn | redeem | expire | adjust
            $table->string('type');
            // Signed: + earned/adjusted up, - redeemed/expired.
            $table->integer('points');
            // What the redeemed points were worth in paisa (redeem rows only).
            $table->bigInteger('value')->default(0);
            // Earned points age out; null for rows that never expire.
            $table->date('expires_at')->nullable();
            $table->string('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('riders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name');
            $table->string('phone')->nullable();
            $table->string('vehicle')->nullable();
            // Cash the rider is holding: their float plus COD collected and not
            // yet settled. Moved only by DeliveryService.
            $table->bigInteger('float_amount')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // One run: an order leaves with a rider and comes back as cash (or not).
        Schema::create('deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignUuid('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('rider_id')->nullable()->constrained('riders')->nullOnDelete();
            $table->foreignId('delivery_zone_id')->nullable()->constrained('delivery_zones')->nullOnDelete();
            $table->foreignId('customer_address_id')->nullable()->constrained('customer_addresses')->nullOnDelete();
            // pending | assigned | out | delivered | failed
            $table->string('status')->default('pending');
            $table->date('business_date')->index();
            $table->timestamp('assigned_at')->nullable();
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->string('failure_reason')->nullable();
            // Cash on delivery owed by the customer, and what the rider actually
            // brought back. Settling files the difference as a cash movement.
            $table->bigInteger('cod_amount')->default(0);
            $table->bigInteger('collected_amount')->default(0);
            $table->timestamp('settled_at')->nullable();
            $table->foreignId('cash_movement_id')->nullable()->constrained('cash_movements')->nullOnDelete();
            $table->string('notes')->nullable();
            $table->timestamps();
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('customer_id')->nullable()->after('customer_phone')->constrained('customers')->nullOnDelete();
            $table->foreignId('customer_address_id')->nullable()->after('customer_id')->constrained('customer_addresses')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignKey('customer_id');
            $table->dropConstrainedForeignKey('customer_address_id');
        });

        Schema::dropIfExists('deliveries');
        Schema::dropIfExists('riders');
        Schema::dropIfExists('loyalty_transactions');
        Schema::dropIfExists('loyalty_accounts');
        Schema::dropIfExists('delivery_zones');
        Schema::dropIfExists('customer_addresses');
        Schema::dropIfExists('customers');
    }
};
