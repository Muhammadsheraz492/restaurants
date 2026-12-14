<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What earns an employee commission. One employee can hold several rules at
     * once — Rs 50 a delivery AND 5% of the drinks they sell — which is why
     * this is a table rather than three columns on the salary structure.
     *
     * The rule is only the promise. What was actually earned is a row in
     * `commissions`, with the rate snapshotted, so editing a rule never
     * rewrites history.
     *
     * Run `php artisan commissions:migrate-rules` BEFORE the migration that
     * drops the old columns, or the existing rules are lost.
     */
    public function up(): void
    {
        Schema::create('commission_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();

            // delivery | order | shift_sales | category_sales | monthly_target
            $table->string('basis', 30);
            // per_unit (a flat amount per event) | percentage (a cut of the value)
            $table->string('rate_type', 20)->default('per_unit');
            // Paisa for per_unit, a whole-number percent for percentage.
            $table->integer('rate')->default(0);

            // What the rule is aimed at: the category for category_sales.
            $table->foreignId('category_id')->nullable()->constrained('categories')->nullOnDelete();
            // What has to be beaten before monthly_target pays, in paisa.
            $table->bigInteger('target_amount')->nullable();

            // A rule can be dated, so a seasonal incentive stops on its own.
            $table->date('valid_from')->nullable();
            $table->date('valid_to')->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('notes')->nullable();

            $table->timestamps();

            // One rule per thing: a waiter cannot hold two "per order" rules,
            // but can hold one per menu category.
            $table->unique(['employee_id', 'basis', 'category_id'], 'commission_rules_unique');
            $table->index(['tenant_id', 'basis']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commission_rules');
    }
};
