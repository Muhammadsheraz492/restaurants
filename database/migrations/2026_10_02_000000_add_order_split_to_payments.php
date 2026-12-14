<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A guest's share of a split bill is settled with a real payment — tender,
 * amount, tax share — like any other. This column says which share it paid,
 * so the split plan can show what each guest still owes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->foreignId('order_split_id')->nullable()->after('order_id')
                ->constrained('order_splits')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('order_split_id');
        });
    }
};
