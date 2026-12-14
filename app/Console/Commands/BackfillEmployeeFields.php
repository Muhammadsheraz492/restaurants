<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Copies every employee's data from the duplicate columns into the ones that
 * are kept, so the migration that drops the duplicates loses nothing:
 *
 *   name        → first_name + last_name
 *   phone       → mobile
 *   cnic        → national_id
 *   designation → position ("Head Chef" → "head_chef")
 *   joined_on   → joining_date
 *
 * Only fills gaps — a value already in the kept column is never overwritten.
 * Run it BEFORE `php artisan migrate`; once the old columns are gone there is
 * nothing left to copy and it says so.
 */
class BackfillEmployeeFields extends Command
{
    protected $signature = 'employees:backfill-fields {--dry-run : Count what would change without writing}';

    protected $description = 'Copy employee data from the duplicate columns into the kept ones (run before migrating)';

    /** Kept column => the duplicate it replaces. */
    private const PAIRS = [
        'mobile' => 'phone',
        'national_id' => 'cnic',
        'position' => 'designation',
        'joining_date' => 'joined_on',
    ];

    public function handle(): int
    {
        if (! Schema::hasColumn('employees', 'name')) {
            $this->info('The duplicate employee columns are already gone — nothing to copy.');

            return self::SUCCESS;
        }

        $dryRun = (bool) $this->option('dry-run');
        $changes = [];

        DB::transaction(function () use ($dryRun, &$changes) {
            $changes['first_name / last_name'] = $this->splitNames($dryRun);

            foreach (self::PAIRS as $kept => $dropped) {
                $query = DB::table('employees')->whereNull($kept)->whereNotNull($dropped);
                $changes[$kept] = $dryRun ? $query->count() : $query->update([$kept => DB::raw($dropped)]);
            }

            $changes['position (as a key)'] = $this->normalisePositions($dryRun);
        });

        foreach ($changes as $field => $count) {
            $this->line(sprintf('  %-24s %d row(s)', $field, $count));
        }

        $this->info($dryRun
            ? 'Dry run — nothing written.'
            : 'Done. The duplicate columns can now be dropped with `php artisan migrate`.');

        return self::SUCCESS;
    }

    /** "Ayesha Khan" → first_name "Ayesha", last_name "Khan", where first_name is empty. */
    private function splitNames(bool $dryRun): int
    {
        $rows = DB::table('employees')
            ->where(fn ($q) => $q->whereNull('first_name')->orWhere('first_name', ''))
            ->orderBy('id')
            ->get(['id', 'name', 'last_name']);

        if (! $dryRun) {
            foreach ($rows as $row) {
                $parts = preg_split('/\s+/', trim((string) $row->name), 2, PREG_SPLIT_NO_EMPTY);

                DB::table('employees')->where('id', $row->id)->update([
                    'first_name' => $parts[0] ?? 'Employee',
                    'last_name' => $row->last_name ?: ($parts[1] ?? ''),
                ]);
            }
        }

        return $rows->count();
    }

    /** A free-typed designation ("Head Chef") becomes a position key ("head_chef"). */
    private function normalisePositions(bool $dryRun): int
    {
        $changed = 0;

        DB::table('employees')->whereNotNull('position')->orderBy('id')->each(function (object $row) use ($dryRun, &$changed) {
            $key = trim(strtolower(preg_replace('/[^a-z0-9]+/i', '_', trim($row->position))), '_');

            if ($key !== $row->position) {
                $changed++;
                if (! $dryRun) {
                    DB::table('employees')->where('id', $row->id)->update(['position' => $key]);
                }
            }
        });

        return $changed;
    }
}
