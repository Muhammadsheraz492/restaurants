<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_items', function (Blueprint $table) {
            // Whether this item is dated at all. Flour is not; yoghurt is.
            $table->boolean('track_expiry')->default(false)->after('sku');
            $table->boolean('allow_negative')->default(true)->after('track_expiry');
        });
    }

    public function down(): void
    {
        Schema::table('inventory_items', function (Blueprint $table) {
            $table->dropColumn(['track_expiry', 'allow_negative']);
        });
    }
};