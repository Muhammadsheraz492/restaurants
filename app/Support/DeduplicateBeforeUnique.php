<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Make a column unique within (tenant, branch) so a unique key can be added
 * over existing data.
 *
 * The branch migrations add keys like (tenant_id, branch_id, name). Data from
 * before the app refused duplicates can hold two rows of one name in a branch
 * (QA made "QA-Day" twice), and MySQL then refuses the key and the deploy
 * stops. The first row of each value keeps it; later ones get a free
 * "Name (2)", "Name (3)" ... (or "CODE-2" for codes). Renamed, never deleted:
 * other records point at them. Values compare as the key does: ignoring case
 * and surrounding spaces. Soft-deleted rows count, as they do for the key.
 */
class DeduplicateBeforeUnique
{
    public static function run(string $table, string $column, string $style = 'name'): int
    {
        $renamed = 0;

        $groups = DB::table($table)
            ->select('tenant_id', 'branch_id', DB::raw("LOWER(TRIM({$column})) AS value_key"))
            ->whereNotNull($column)
            ->groupBy('tenant_id', 'branch_id', DB::raw("LOWER(TRIM({$column}))"))
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($groups as $group) {
            $sameBranch = fn () => DB::table($table)
                ->where('tenant_id', $group->tenant_id)
                ->when($group->branch_id === null, fn ($q) => $q->whereNull('branch_id'), fn ($q) => $q->where('branch_id', $group->branch_id));

            $rows = $sameBranch()
                ->whereRaw("LOWER(TRIM({$column})) = ?", [$group->value_key])
                ->orderBy('id')
                ->get(['id', $column]);

            foreach ($rows->skip(1) as $row) {
                $n = 2;
                do {
                    $candidate = $style === 'code'
                        ? trim($row->{$column}).'-'.$n
                        : trim($row->{$column})." ({$n})";
                    $n++;
                } while ($sameBranch()->whereRaw("LOWER(TRIM({$column})) = ?", [mb_strtolower($candidate)])->exists());

                DB::table($table)->where('id', $row->id)->update([$column => $candidate]);
                $renamed++;
            }
        }

        return $renamed;
    }
}
