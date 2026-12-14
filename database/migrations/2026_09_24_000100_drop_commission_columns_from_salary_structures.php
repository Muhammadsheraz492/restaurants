<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The single commission rule has moved to `commission_rules`, where an
     * employee can hold several at once.
     *
     * Run `php artisan commissions:migrate-rules` FIRST — this drops the
     * columns it reads from. minimum_guaranteed stays: it belongs to the
     * salary structure, not to any one rule.
     */
    public function up(): void
    {
        Schema::table('salary_structures', function (Blueprint $table) {
            $table->dropColumn(['commission_type', 'commission_rate', 'commission_basis']);
        });
    }

    public function down(): void
    {
        Schema::table('salary_structures', function (Blueprint $table) {
            $table->string('commission_type', 20)->nullable()->after('base_amount');
            $table->integer('commission_rate')->nullable()->after('commission_type');
            $table->string('commission_basis', 30)->nullable()->after('commission_rate');
        });
    }
};
