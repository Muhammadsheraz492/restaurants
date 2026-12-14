<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('register_sessions', function (Blueprint $table) {
            // An optional funding account makes a petty-cash advance a real
            // transfer (Cash/Bank -> Petty Cash). Null means the advance is
            // held as a draft until the employee closes and accounts posts it.
            $table->foreignId('source_account_id')->nullable()->after('branch_id')
                ->constrained('accounts')->nullOnDelete();
            $table->string('opening_journal_reference')->nullable()->after('variance');
            $table->string('closing_journal_reference')->nullable()->after('opening_journal_reference');
        });
    }

    public function down(): void
    {
        Schema::table('register_sessions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('source_account_id');
            $table->dropColumn(['opening_journal_reference', 'closing_journal_reference']);
        });
    }
};
