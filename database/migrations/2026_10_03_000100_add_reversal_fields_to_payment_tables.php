<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['supplier_payments', 'customer_payments'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->timestamp('reversed_at')->nullable()->after('notes');
                $table->foreignId('reversed_by')->nullable()->after('reversed_at')->constrained('users')->nullOnDelete();
                $table->string('reversal_reason')->nullable()->after('reversed_by');
                $table->index(['tenant_id', 'reversed_at']);
            });
        }
    }

    public function down(): void
    {
        foreach (['supplier_payments', 'customer_payments'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->dropForeign(['reversed_by']);
                $table->dropIndex(['tenant_id', 'reversed_at']);
                $table->dropColumn(['reversed_at', 'reversed_by', 'reversal_reason']);
            });
        }
    }
};
