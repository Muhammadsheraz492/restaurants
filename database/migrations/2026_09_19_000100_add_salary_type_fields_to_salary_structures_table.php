<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How someone is paid, as one choice rather than a boolean plus a toggle:
 *
 *   fixed       base pay only
 *   hybrid      base pay + commission
 *   commission  commission only (base forced to 0), with an optional floor
 *
 * The commission fields are only the RULES. What was actually earned will be a
 * row per event in a `commissions` ledger — a later phase, as is payroll using
 * these fields. Every existing structure is a plain fixed salary.
 *
 * New migration rather than an edit: salary_structures has already run.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('salary_structures', function (Blueprint $table) {
            $table->string('salary_type', 20)->default('fixed')->after('pay_type');
            $table->string('commission_type', 20)->nullable()->after('overtime_hourly');
            $table->integer('commission_rate')->nullable()->after('commission_type');
            $table->string('commission_basis', 30)->nullable()->after('commission_rate');
            $table->bigInteger('minimum_guaranteed')->nullable()->after('commission_basis');
        });
    }

    public function down(): void
    {
        Schema::table('salary_structures', function (Blueprint $table) {
            $table->dropColumn(['salary_type', 'commission_type', 'commission_rate', 'commission_basis', 'minimum_guaranteed']);
        });
    }
};