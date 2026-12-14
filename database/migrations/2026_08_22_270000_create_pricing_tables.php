<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A price rule is a deal: happy hour, a category discount, a fixed
        // promo price. Which orders/lines it touches is `scope` + target;
        // WHEN it applies lives in price_rule_conditions.
        Schema::create('price_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('name');
            $table->string('code')->nullable();
            $table->string('description')->nullable();
            // item  — repriced/discounted per matching line
            // order — a discount on the whole bill
            $table->string('scope')->default('item');
            // For item scope: limit to a category or a single menu item.
            // null target = every item.
            $table->string('target_type')->nullable();   // category | menu_item
            $table->unsignedBigInteger('target_id')->nullable();
            // percent | amount | fixed_price  (fixed_price only makes sense per item)
            $table->string('discount_type')->default('percent');
            // percent: 0-100 (2dp). amount/fixed_price: whole paisa.
            $table->decimal('discount_value', 12, 2)->default(0);
            // Lowest number wins first; a non-stackable rule ends the search.
            $table->unsignedSmallInteger('priority')->default(100);
            $table->boolean('stackable')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // The when. Each row narrows the rule; ALL conditions must pass.
        // Ramadan-style overrides are just a date_range condition on a rule
        // whose time_window differs from the everyday one.
        Schema::create('price_rule_conditions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('price_rule_id')->constrained('price_rules')->cascadeOnDelete();
            // day_of_week | time_window | date_range | order_type | min_spend
            $table->string('type');
            // day_of_week: {"days":[1,2,3]} (1=Mon..7=Sun, ISO)
            // time_window: {"from":"15:00","to":"18:00"}
            // date_range:  {"from":"2026-03-01","to":"2026-03-30"}
            // order_type:  {"types":["dine_in","takeaway"]}
            // min_spend:   {"amount":150000}
            $table->json('payload');
            $table->timestamps();
        });

        // A combo sells at one fixed price; its components are chosen at the
        // till and each still resolves its own recipe, so food cost and stock
        // deduction stay accurate.
        Schema::create('combos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('category_id')->nullable()->constrained('categories')->nullOnDelete();
            $table->foreignId('tax_id')->nullable()->constrained('taxes')->nullOnDelete();
            $table->string('name');
            $table->string('code')->nullable();
            $table->string('description')->nullable();
            // The whole deal's price, whole paisa.
            $table->bigInteger('price')->default(0);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        // "Choose a pizza", "Choose a drink".
        Schema::create('combo_slots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('combo_id')->constrained('combos')->cascadeOnDelete();
            $table->string('name');
            $table->unsignedSmallInteger('min_choices')->default(1);
            $table->unsignedSmallInteger('max_choices')->default(1);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        // What can fill a slot. price_delta charges extra for an upgrade
        // (a large drink inside a regular combo).
        Schema::create('combo_slot_options', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('combo_slot_id')->constrained('combo_slots')->cascadeOnDelete();
            $table->foreignId('menu_item_variant_id')->constrained('menu_item_variants')->cascadeOnDelete();
            $table->bigInteger('price_delta')->default(0);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::table('order_items', function (Blueprint $table) {
            // Which rule set this line's price, and where its discount came
            // from — so "discount split by source" is a straight group-by.
            $table->foreignId('price_rule_id')->nullable()->after('line_discount')->constrained('price_rules')->nullOnDelete();
            // rule | manual | loyalty  (null = no discount)
            $table->string('discount_source')->nullable()->after('price_rule_id');
            // A combo sold as several lines: combo_id marks the deal, and
            // combo_line_key groups the components of ONE sale of it.
            $table->foreignId('combo_id')->nullable()->after('discount_source')->constrained('combos')->nullOnDelete();
            $table->string('combo_line_key')->nullable()->after('combo_id');
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropConstrainedForeignKey('price_rule_id');
            $table->dropConstrainedForeignKey('combo_id');
            $table->dropColumn(['discount_source', 'combo_line_key']);
        });

        Schema::dropIfExists('combo_slot_options');
        Schema::dropIfExists('combo_slots');
        Schema::dropIfExists('combos');
        Schema::dropIfExists('price_rule_conditions');
        Schema::dropIfExists('price_rules');
    }
};
