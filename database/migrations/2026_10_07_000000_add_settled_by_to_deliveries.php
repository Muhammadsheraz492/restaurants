<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Who took the rider's cash in, and into which drawer. A COD sale stays
        // in the drawer of the cashier who sent the order; when somebody else
        // receives the cash, both drawers are told at close who owes whom.
        Schema::table('deliveries', function (Blueprint $table) {
            $table->foreignId('settled_by')->nullable()->after('settled_at')
                ->constrained('users')->nullOnDelete();
            $table->foreignId('settled_session_id')->nullable()->after('settled_by')
                ->constrained('register_sessions')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('deliveries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('settled_session_id');
            $table->dropConstrainedForeignId('settled_by');
        });
    }
};
