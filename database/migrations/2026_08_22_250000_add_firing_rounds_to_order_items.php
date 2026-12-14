<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->timestamp('fired_at')->nullable()->after('is_voided');
            // Which kitchen round this line went out with (1, 2, 3 ...), so a
            // reprint or an audit can tell the first course from the second.
            $table->unsignedSmallInteger('fired_round')->nullable()->after('fired_at');
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn(['fired_at', 'fired_round']);
        });
    }
};
