<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A wastage document groups everything thrown away in one go. Posting it
        // writes one negative `wastage` stock movement per line, carrying the
        // line's reason code so "wastage by reason" reports off the ledger.
        Schema::create('wastages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('number');
            $table->date('business_date')->index();
            $table->string('notes')->nullable();
            // Total cost written off, whole paisa (sum of line values).
            $table->bigInteger('total_value')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('wastage_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('wastage_id')->constrained('wastages')->cascadeOnDelete();
            $table->foreignId('inventory_item_id')->constrained('inventory_items')->cascadeOnDelete();
            $table->foreignId('unit_id')->constrained('units')->cascadeOnDelete();
            // Positive quantity as entered; the movement is written negative.
            $table->decimal('quantity', 16, 4);
            $table->decimal('quantity_base', 16, 4);
            // spoilage | breakage | staff_meal | complaint | training | expiry
            $table->string('reason_code')->index();
            $table->string('reason')->nullable();
            $table->decimal('unit_cost', 14, 4)->default(0);
            $table->bigInteger('value')->default(0);
            $table->timestamps();
        });

        // A stock count freezes the theoretical on-hand per item when opened,
        // collects counted quantities, then posts count_correction movements for
        // the variances. Posted counts are immutable.
        Schema::create('stock_counts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('number');
            // open | posted | cancelled
            $table->string('status')->default('open')->index();
            $table->date('business_date')->index();
            $table->string('notes')->nullable();
            $table->timestamp('posted_at')->nullable();
            $table->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('stock_count_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('stock_count_id')->constrained('stock_counts')->cascadeOnDelete();
            $table->foreignId('inventory_item_id')->constrained('inventory_items')->cascadeOnDelete();
            // Frozen at open: what the system believed was on hand.
            $table->decimal('theoretical_base', 16, 4)->default(0);
            // Null until the counter enters a figure - distinct from "counted 0".
            $table->decimal('counted_base', 16, 4)->nullable();
            $table->decimal('variance_base', 16, 4)->default(0);
            $table->decimal('unit_cost', 14, 4)->default(0);
            $table->bigInteger('variance_value')->default(0);
            $table->string('note')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_count_lines');
        Schema::dropIfExists('stock_counts');
        Schema::dropIfExists('wastage_lines');
        Schema::dropIfExists('wastages');
    }
};
