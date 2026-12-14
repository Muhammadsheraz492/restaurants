<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A cashier's till session for one shift on one terminal. Cash is
        // reconciled at close: expected (computed) vs counted (a blind entry).
        Schema::create('register_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            // Optional terminal/register identifier for multi-till branches.
            $table->string('terminal')->nullable();
            $table->foreignId('cashier_id')->nullable()->constrained('users')->nullOnDelete();
            // The trading day this session belongs to (see BusinessDayService).
            $table->date('business_date')->nullable()->index();
            // open | closed. A closed session is immutable.
            $table->string('status')->default('open')->index();

            // Money totals, integer paisa.
            $table->bigInteger('opening_float')->default(0); // cash placed in the drawer at open
            $table->bigInteger('expected_cash')->nullable();  // computed at close
            $table->bigInteger('counted_cash')->nullable();   // blind-counted by the cashier at close
            $table->bigInteger('variance')->nullable();        // counted - expected

            $table->timestamp('opened_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        // Append-only cash ledger for a session. Rows are never edited or deleted;
        // a correction is a new opposing row (req: "corrections are new rows").
        Schema::create('cash_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('register_session_id')->constrained('register_sessions')->cascadeOnDelete();
            $table->string('type')->index();
            $table->string('direction');
            $table->bigInteger('amount');              // always positive paisa
            $table->string('reason_code')->nullable(); // e.g. supplier, staff_advance
            $table->string('reason')->nullable();      // free-text note
            $table->string('attachment')->nullable();  // path/URL to a receipt scan
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('register_session_id')->nullable()->after('cashier_id')
                ->constrained('register_sessions')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('register_session_id');
        });
        Schema::dropIfExists('cash_movements');
        Schema::dropIfExists('register_sessions');
    }
};
