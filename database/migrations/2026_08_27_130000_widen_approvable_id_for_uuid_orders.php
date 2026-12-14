<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `approvals.approvable_id` was a bigint, but the table is polymorphic across
 * models with different key types: an OrderItem has an integer id while an
 * Order has a UUID. Logging anything against an order therefore died with
 *
 *   Incorrect integer value: 'a293ce79-…' for column 'approvable_id'
 *
 * which is what a cashier hit the moment they tried to void a sale.
 *
 * A string column holds both. Existing integer ids convert cleanly.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('approvals', function (Blueprint $table) {
            $table->string('approvable_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Anything logged against a UUID-keyed model cannot fit in a bigint, so
        // those rows go rather than blocking the rollback.
        Schema::table('approvals', function (Blueprint $table) {
            $table->unsignedBigInteger('approvable_id')->nullable()->change();
        });
    }
};
