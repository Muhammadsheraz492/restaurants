<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Turns the till session into a two-person handshake.
 *
 * It used to be self-service: a cashier opened their own drawer with whatever
 * float they typed in, and anyone could close it. The float was therefore set by
 * the person holding the cash, and a shortage had nobody's name on it.
 *
 * The flow is now:
 *
 *   PENDING          a manager opens a drawer FOR a cashier with a set float
 *      ↓ cashier verifies the cash is really there (counted_float recorded)
 *   OPEN             the cashier can ring sales
 *      ↓ cashier declares a blind end-of-day count
 *   AWAITING_CLOSE   expected cash is still hidden from the cashier
 *      ↓ manager sees counted vs expected vs variance and confirms
 *   CLOSED           immutable
 *
 * `counted_cash` / `expected_cash` / `variance` keep their meaning — they are
 * what was finally accepted at close. The new columns record the two moments
 * before it: what the cashier found in the drawer at open, and what they
 * declared at the end of the shift.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('register_sessions', function (Blueprint $table) {
            // Who opened the drawer for this cashier. Distinct from closed_by.
            $table->foreignId('opened_by')->nullable()->after('cashier_id')
                ->constrained('users')->nullOnDelete();

            // The cashier's own count of the opening float, and how far it was
            // from what the manager said they were putting in.
            $table->bigInteger('counted_float')->nullable()->after('opening_float');
            $table->bigInteger('float_variance')->nullable()->after('counted_float');
            $table->timestamp('verified_at')->nullable()->after('opened_at');

            // The blind end-of-day count, before a manager has seen it.
            $table->bigInteger('declared_cash')->nullable()->after('float_variance');
            $table->timestamp('declared_at')->nullable()->after('verified_at');
        });

        // Existing rows were opened under the old self-service flow: the cashier
        // both opened and verified them, so treat the float as already counted.
        DB::table('register_sessions')
            ->whereNull('opened_by')
            ->update([
                'opened_by' => DB::raw('cashier_id'),
                'counted_float' => DB::raw('opening_float'),
                'float_variance' => 0,
                'verified_at' => DB::raw('opened_at'),
            ]);

        // Their closing count was already a blind entry, so it doubles as the
        // declaration for anything that has since been closed.
        DB::table('register_sessions')
            ->where('status', 'closed')
            ->whereNull('declared_cash')
            ->update([
                'declared_cash' => DB::raw('counted_cash'),
                'declared_at' => DB::raw('closed_at'),
            ]);
    }

    public function down(): void
    {
        // Anything mid-handshake collapses back to the nearest old state.
        DB::table('register_sessions')->where('status', 'pending')->delete();
        DB::table('register_sessions')->where('status', 'awaiting_close')->update(['status' => 'open']);

        Schema::table('register_sessions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('opened_by');
            $table->dropColumn([
                'counted_float',
                'float_variance',
                'verified_at',
                'declared_cash',
                'declared_at',
            ]);
        });
    }
};
