<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A kitchen/prep station (Grill, Fry, Bar, ...). Items route to a station
        // via the station_menu_item map; unmapped items fall back to the tenant's
        // default station. A station may own an optional network printer for KOTs.
        Schema::create('stations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('name');
            $table->string('code')->nullable();
            $table->string('color', 9)->nullable();          // hex accent for the board column
            $table->string('printer_target')->nullable();    // host:port for optional KOT printing
            $table->boolean('is_default')->default(false);    // catches items with no explicit mapping
            $table->boolean('is_active')->default(true);
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });

        // Which menu items are prepared at which station. A single item may fan
        // out to more than one station (e.g. a combo). Many-to-many pivot.
        Schema::create('station_menu_item', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('station_id')->constrained('stations')->cascadeOnDelete();
            $table->foreignId('menu_item_id')->constrained('menu_items')->cascadeOnDelete();
            $table->timestamps();
        });

        // A ticket is one order's worth of work for one station, created when the
        // order is fired ("Send to kitchen"). Its lines are SNAPSHOTS: the order's
        // own items are rewritten on every cart edit, so a ticket must not depend
        // on them (order_item_id is a nullable reference only).
        Schema::create('kitchen_tickets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('station_id')->constrained('stations')->cascadeOnDelete();
            $table->foreignUuid('order_id')->nullable()->constrained('orders')->nullOnDelete();

            // Snapshots so the board reads without touching the order.
            $table->integer('order_number')->nullable();
            $table->string('order_type')->nullable();
            $table->string('table_label')->nullable();
            $table->date('business_date')->nullable()->index();

            $table->unsignedInteger('round')->default(1);     // fire round (reserved for future re-fires)
            // new | preparing | bumped | cancelled
            $table->string('status')->default('new')->index();
            $table->text('notes')->nullable();

            // Ticket-level ageing/lifecycle stamps.
            $table->timestamp('prep_started_at')->nullable();
            $table->timestamp('bumped_at')->nullable();
            $table->timestamp('recalled_at')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('bumped_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // The individual lines on a ticket. Name/quantity/modifiers/halves are all
        // snapshotted; per-item stamps let a station bump lines independently.
        Schema::create('kitchen_ticket_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('kitchen_ticket_id')->constrained('kitchen_tickets')->cascadeOnDelete();
            $table->foreignId('order_item_id')->nullable()->constrained('order_items')->nullOnDelete();
            $table->foreignId('menu_item_id')->nullable()->constrained('menu_items')->nullOnDelete();

            $table->string('name');
            $table->integer('quantity')->default(1);
            $table->json('modifiers')->nullable();  // ["+ Extra cheese", ...] snapshot
            $table->json('halves')->nullable();      // ["½ Pepperoni", "½ Margherita"] snapshot
            $table->boolean('is_half_and_half')->default(false);
            $table->text('notes')->nullable();

            // new | preparing | bumped
            $table->string('status')->default('new');
            $table->timestamp('prep_started_at')->nullable();
            $table->timestamp('bumped_at')->nullable();
            $table->timestamp('recalled_at')->nullable();
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });

        // Marks the moment an order was fired to the kitchen. Null = not yet sent.
        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('confirmed_at')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('confirmed_at');
        });
        Schema::dropIfExists('kitchen_ticket_items');
        Schema::dropIfExists('kitchen_tickets');
        Schema::dropIfExists('station_menu_item');
        Schema::dropIfExists('stations');
    }
};
