<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Which rule earned this row.
     *
     * It matters now that an employee can hold several rules: one paid order
     * can pay a waiter twice — once for the order, once for the drinks on it —
     * so the rule is part of what makes a ledger row unique, not just the
     * event that caused it.
     */
    public function up(): void
    {
        Schema::table('commissions', function (Blueprint $table) {
            $table->foreignId('commission_rule_id')->nullable()->after('salary_structure_id')
                ->constrained('commission_rules')->nullOnDelete();
            $table->foreignId('category_id')->nullable()->after('basis')
                ->constrained('categories')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('commissions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('category_id');
            $table->dropConstrainedForeignId('commission_rule_id');
        });
    }
};
