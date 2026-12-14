<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A floor is one plan the waiter can look at: Ground, Terrace, Hall B.
        Schema::create('floors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('name');
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // x/y are the drag position on the floor plan, stored as PERCENTAGES of
        // the plan area so the layout survives any canvas size or screen.
        Schema::create('dining_tables', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('floor_id')->constrained('floors')->cascadeOnDelete();
            $table->string('number');
            $table->unsignedSmallInteger('seats')->default(4);
            $table->decimal('x', 6, 2)->default(10);
            $table->decimal('y', 6, 2)->default(10);
            // square | round — drawn differently on the plan.
            $table->string('shape')->default('square');
            // free | seated | ordered | billed. Derived from the live session,
            // kept here so the plan renders from one cheap query.
            $table->string('status')->default('free');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // One visit: seated at a table, ordering, billed, then closed. The whole
        // waiter flow hangs off this row, and it is what turn-time measures.
        Schema::create('table_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('dining_table_id')->constrained('dining_tables')->cascadeOnDelete();
            // The waiter looking after this table; transfers rewrite it and log
            // an approval row.
            $table->foreignId('waiter_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('opened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            // How many people are actually sitting there — drives average cover value.
            $table->unsignedSmallInteger('covers')->default(1);
            // open | closed
            $table->string('status')->default('open');
            $table->date('business_date')->index();
            $table->timestamp('seated_at');
            $table->timestamp('closed_at')->nullable();
            // When two tables are merged, the absorbed session points at the
            // surviving one and is closed.
            $table->foreignId('merged_into_id')->nullable()->constrained('table_sessions')->nullOnDelete();
            $table->string('notes')->nullable();
            $table->timestamps();
        });

        // A split is a child bill carved out of one order: by item, or an even
        // share for N people (allocated with Money::allocate so the paisa add up).
        Schema::create('order_splits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('order_id')->constrained('orders')->cascadeOnDelete();
            // 1-based label shown to the guest ("Bill 2 of 4").
            $table->unsignedSmallInteger('sequence');
            // by_item | evenly
            $table->string('method');
            $table->string('label')->nullable();
            // What this share owes, whole paisa.
            $table->bigInteger('amount')->default(0);
            $table->bigInteger('amount_paid')->default(0);
            // unpaid | paid
            $table->string('status')->default('unpaid');
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
        });

        // Which order lines belong to a by-item split. An evenly-split bill has
        // no rows here — its share is a straight fraction of the order total.
        Schema::create('order_split_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('order_split_id')->constrained('order_splits')->cascadeOnDelete();
            $table->foreignId('order_item_id')->constrained('order_items')->cascadeOnDelete();
            $table->bigInteger('amount')->default(0);
            $table->timestamps();
        });

        // Hook orders into table service. Nullable throughout: takeaway and
        // delivery orders never touch a table.
        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('dining_table_id')->nullable()->after('table_label')->constrained('dining_tables')->nullOnDelete();
            $table->foreignId('table_session_id')->nullable()->after('dining_table_id')->constrained('table_sessions')->nullOnDelete();
            $table->foreignId('waiter_id')->nullable()->after('cashier_id')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignKey('dining_table_id');
            $table->dropConstrainedForeignKey('table_session_id');
            $table->dropConstrainedForeignKey('waiter_id');
        });

        Schema::dropIfExists('order_split_items');
        Schema::dropIfExists('order_splits');
        Schema::dropIfExists('table_sessions');
        Schema::dropIfExists('dining_tables');
        Schema::dropIfExists('floors');
    }
};
