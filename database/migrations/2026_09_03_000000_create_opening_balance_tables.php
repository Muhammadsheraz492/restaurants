<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What the business had on the day the books went live.
     *
     * The Capital screen owns a single per-tenant worksheet: the owner types
     * each balance-sheet account's opening amount, then FINALIZES it, which
     * posts one balanced journal entry (the plug line lands on Opening Balance
     * Equity 3500, just like a supplier's opening balance does) and locks the
     * worksheet forever. Lines stay in this table so the screen can show what
     * was entered even after the posting has been flattened into the journal.
     */
    public function up(): void
    {
        Schema::create('opening_balance_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            // The day the entry is dated — what the balances were on that day.
            $table->date('business_date');
            // draft | posted
            $table->string('status')->default('draft');
            $table->bigInteger('total_debit')->default(0);
            $table->bigInteger('total_credit')->default(0);
            // The journal reference once finalized (JE-XXXX).
            $table->string('reference')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->timestamps();
        });

        Schema::create('opening_balance_lines', function (Blueprint $table) {
            $table->id();
            // Every tenant-owned table carries tenant_id (the models use the
            // BelongsToTenant trait, whose global scope filters on it).
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('opening_balance_entry_id')->constrained()->cascadeOnDelete();
            $table->foreignId('account_id')->constrained('accounts')->cascadeOnDelete();
            // The amount on the account's normal side (debit for an asset,
            // credit for a liability/equity). One of the two is always zero.
            $table->bigInteger('debit')->default(0);
            $table->bigInteger('credit')->default(0);
            $table->timestamps();

            $table->unique(['opening_balance_entry_id', 'account_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('opening_balance_lines');
        Schema::dropIfExists('opening_balance_entries');
    }
};
