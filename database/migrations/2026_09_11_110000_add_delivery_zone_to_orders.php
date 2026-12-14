<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The zone a delivery is going to, picked at the till. A saved address
     * suggests one, but a walk-in phone order with no customer on file still
     * needs a zone for its fee — and a cashier can override the suggestion.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('delivery_zone_id')->nullable()->after('customer_address_id')
                ->constrained('delivery_zones')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('delivery_zone_id');
        });
    }
};
