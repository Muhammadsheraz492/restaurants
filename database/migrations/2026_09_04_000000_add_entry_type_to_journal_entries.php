<?php

use App\Models\JournalEntry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What KIND of posting a journal entry is, and whether it has been undone.
     *
     * The journal already knew what produced a posting (`source_type`), but a
     * class name is not a business label — the screens need "Sale", "Purchase",
     * "Expense". `entry_type` carries that label's key, set once when the
     * posting is written, so a manual entry can also declare itself General or
     * an Adjustment.
     *
     * Reversal is append-only, like everything else in the journal: reversing
     * an entry writes a NEW mirrored posting that carries `reversal_of` (the
     * reference it undoes) and stamps `reversed_at` on the rows it undid, so
     * neither side is ever edited away.
     */
    public function up(): void
    {
        Schema::table('journal_entries', function (Blueprint $table) {
            $table->string('entry_type', 30)->default(JournalEntry::TYPE_GENERAL)->after('reference')->index();
            // The reference this posting reverses (set on the reversal's rows).
            $table->string('reversal_of')->nullable()->after('entry_type')->index();
            // When this posting was reversed (set on the ORIGINAL's rows).
            $table->timestamp('reversed_at')->nullable()->after('reversal_of');
        });

        // Everything already in the journal was written by a document, so its
        // type can be read straight off the source class.
        foreach (JournalEntry::SOURCE_TYPES as $class => $type) {
            DB::table('journal_entries')
                ->where('source_type', $class)
                ->update(['entry_type' => $type]);
        }
    }

    public function down(): void
    {
        Schema::table('journal_entries', function (Blueprint $table) {
            $table->dropIndex(['entry_type']);
            $table->dropIndex(['reversal_of']);
            $table->dropColumn(['entry_type', 'reversal_of', 'reversed_at']);
        });
    }
};
