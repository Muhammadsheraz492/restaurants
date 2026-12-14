<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use Illuminate\Console\Command;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Give every row that has no branch the restaurant's default branch.
 *
 * Branch columns were added to existing tables as nullable, so a server with
 * history keeps rows whose branch_id is empty. Branch screens filter with
 * `branch_id = ?`, and SQL `=` never matches NULL, so those rows are invisible
 * in every branch.
 *
 * Every table with both branch_id and tenant_id is found from the database
 * itself, so a table that gains the column later is covered without editing
 * this command. The default branch is the tenant's main branch (then its first
 * active one, then its oldest).
 *
 * Left alone, because an empty branch means something there:
 *  - every settings table (settings, payroll_settings, attendance_settings and
 *    any *_settings added later): the empty-branch row is the restaurant-wide
 *    default and a branch row only overrides it. Giving the default a branch
 *    would leave every other branch with no settings to fall back to.
 *
 * Users: an empty branch_id gets the main branch like any other row. A login
 * also needs a branch membership (branch_user) to reach a branch, so a
 * non-admin user with none is given the main branch as their membership and
 * current branch - without it they stay locked out ("Your active branch is
 * unavailable", SET-007). Admins see every branch anyway.
 *
 * Shared when empty: on the tables in SHARED_WHEN_NULL an empty branch means
 * "every branch sees it" (the screens read `branch_id = ? OR branch_id IS
 * NULL`). They get the main branch too (product decision): in a restaurant
 * with several branches those rows then belong to the main branch only.
 * --keep-shared leaves them shared instead, for restaurants with several
 * branches.
 *
 * Run on the server after `php artisan migrate`:
 *
 *   php artisan branch:backfill --dry-run    # report only, writes nothing
 *   php artisan branch:backfill
 */
class BackfillBranchData extends Command
{
    protected $signature = 'branch:backfill
                            {--tenant= : Only this tenant id}
                            {--dry-run : Report what would change without writing}
                            {--keep-shared : For restaurants with several branches, leave shared-when-empty rows shared}
                            {--ignore-pending : Run even though migrations are still pending}';

    protected $description = 'Fill an empty branch_id with the restaurant\'s default branch on every branch-scoped table';

    /** An empty branch is meaningful here; never filled. table => why */
    public const NEVER_FILL = [
        'settings' => 'empty = restaurant-wide default (currency, timezone, branding, receipt)',
    ];

    /** settings, payroll_settings, attendance_settings and any later *_settings. */
    public static function neverFill(string $table): bool
    {
        return isset(self::NEVER_FILL[$table]) || $table === 'settings' || str_ends_with($table, '_settings');
    }

    /** An empty branch means "shared by every branch" on these. */
    public const SHARED_WHEN_NULL = [
        'customers',
        'delivery_zones',
        'dining_tables',
        'expense_categories',
        'floors',
        'journal_entries',
        'salary_components',
        'shifts',
        'stations',
    ];

    private bool $dryRun = false;

    public function handle(): int
    {
        $this->dryRun = (bool) $this->option('dry-run');

        if ($this->dryRun) {
            $this->warn('Dry run - nothing will be written.');
        }

        // Migrations add the branch columns; filling before they ran would
        // leave the newest tables out.
        if (! $this->option('ignore-pending') && ! $this->migrationsAreUpToDate(app('migrator'))) {
            return self::FAILURE;
        }

        $tenants = Tenant::query()
            ->when($this->option('tenant'), fn ($q, $id) => $q->whereKey($id))
            ->orderBy('id')
            ->get();

        if ($tenants->isEmpty()) {
            $this->error('No tenant found.');

            return self::FAILURE;
        }

        $tables = $this->branchTables();
        $this->info(count($tables).' tables have branch_id and tenant_id.');

        $filled = [];
        $leftShared = [];
        $skipped = [];
        $access = [];

        foreach ($tenants as $tenant) {
            $branches = DB::table('branches')->where('tenant_id', $tenant->id)
                ->orderByDesc('is_main')->orderByDesc('is_active')->orderBy('id')
                ->pluck('id');

            if ($branches->isEmpty()) {
                $this->warn("  tenant #{$tenant->id} ({$tenant->name}) has no branch - skipped.");

                continue;
            }

            $default = (int) $branches->first();
            $several = $branches->count() > 1;
            $label = "#{$tenant->id} {$tenant->name}";

            foreach ($tables as $table) {
                if (self::neverFill($table)) {
                    continue;
                }

                $query = DB::table($table)->where('tenant_id', $tenant->id)->whereNull('branch_id');
                $count = (clone $query)->count();

                if ($count === 0) {
                    continue;
                }

                if ($several && in_array($table, self::SHARED_WHEN_NULL, true) && $this->option('keep-shared')) {
                    $leftShared[] = [$label, $table, $count];

                    continue;
                }

                [$done, $clashes] = $this->fillTable($table, $query, $default);

                if ($done > 0) {
                    $filled[] = [$label, $table, $done, $default];
                }
                foreach ($clashes as [$id, $what]) {
                    $skipped[] = [$label, $table, $id, $what];
                }
            }

            foreach ($this->giveUsersAccess($tenant->id, $default) as $user) {
                $access[] = [$label, $user->id, $user->name, $user->email, $default];
            }
        }

        $this->newLine();
        $this->info($this->dryRun ? 'Would fill:' : 'Filled:');
        $filled === []
            ? $this->line('  nothing - every row already has a branch.')
            : $this->table(['Tenant', 'Table', 'Rows', 'Branch id'], $filled);

        if ($leftShared !== []) {
            $this->newLine();
            $this->info('Left shared (--keep-shared):');
            $this->table(['Tenant', 'Table', 'Rows'], $leftShared);
        }

        if ($access !== []) {
            $this->newLine();
            $this->info($this->dryRun ? 'Would give branch access to:' : 'Gave branch access to:');
            $this->table(['Tenant', 'User id', 'Name', 'Email', 'Branch id'], $access);
        }

        if ($skipped !== []) {
            $this->newLine();
            $this->warn('Not filled - the main branch already has one with the same value (a duplicate; merge or delete it by hand):');
            $this->table(['Tenant', 'Table', 'Row id', 'Already in the main branch'], $skipped);
        }

        $this->newLine();
        $this->info('Never filled, by design:');
        foreach (self::NEVER_FILL as $table => $why) {
            $this->line("  {$table}: {$why}");
        }
        $more = array_values(array_filter($tables, fn ($t) => self::neverFill($t) && ! isset(self::NEVER_FILL[$t])));
        if ($more !== []) {
            $this->line('  '.implode(', ', $more).': empty = restaurant-wide default; a branch row only overrides it');
        }

        return self::SUCCESS;
    }
    /**
     * Non-admin logins with no branch membership: give them their branch
     * (the main branch when they had none) as membership and current branch.
     *
     * @return \Illuminate\Support\Collection<int, object> the users given access
     */
    private function giveUsersAccess(int $tenantId, int $branchId): \Illuminate\Support\Collection
    {
        $admins = DB::table('model_has_roles as m')
            ->join('roles as r', 'r.id', '=', 'm.role_id')
            ->where('r.name', 'admin')
            ->where('m.model_type', 'App\\Models\\User')
            ->pluck('m.model_id');

        $users = DB::table('users')
            ->where('tenant_id', $tenantId)
            ->whereNotIn('id', $admins)
            ->whereNotExists(fn ($q) => $q->from('branch_user')->whereColumn('branch_user.user_id', 'users.id'))
            ->orderBy('id')
            ->get(['id', 'name', 'email', 'branch_id', 'current_branch_id']);

        if ($this->dryRun) {
            return $users;
        }

        $now = now();
        foreach ($users as $user) {
            $branch = (int) ($user->branch_id ?? $branchId);

            DB::table('branch_user')->insertOrIgnore([
                'branch_id' => $branch, 'user_id' => $user->id, 'is_default' => true,
                'created_at' => $now, 'updated_at' => $now,
            ]);
            DB::table('users')->where('id', $user->id)->update([
                'branch_id' => $branch,
                'current_branch_id' => $user->current_branch_id ?? $branch,
            ]);
        }

        return $users;
    }

    private function fillTable(string $table, \Illuminate\Database\Query\Builder $query, int $branchId): array
    {
        $keys = $this->uniqueKeysWithBranch($table);

        if ($keys === []) {
            $count = (clone $query)->count();
            if (! $this->dryRun) {
                $query->update(['branch_id' => $branchId]);
            }

            return [$count, []];
        }

        $done = 0;
        $clashes = [];
        $claimed = [];

        foreach ((clone $query)->orderBy('id')->get() as $row) {
            $clash = null;
            $mine = [];

            foreach ($keys as $columns) {
                $others = array_values(array_diff($columns, ['branch_id']));
                $values = array_map(fn ($c) => $row->{$c} ?? null, $others);

                // MySQL lets NULLs repeat in a unique key, so a NULL part never clashes.
                if (in_array(null, $values, true)) {
                    continue;
                }

                $signature = implode('|', $others).'='.implode('|', $values);
                $mine[] = $signature;

                $taken = isset($claimed[$signature]) || DB::table($table)
                    ->where('branch_id', $branchId)
                    ->where(fn ($q) => array_map(fn ($c, $v) => $q->where($c, $v), $others, $values))
                    ->exists();

                if ($taken) {
                    $clash = collect($others)->filter(fn ($c) => $c !== 'tenant_id')
                        ->map(fn ($c) => "{$c} \"{$row->{$c}}\"")->implode(', ');

                    break;
                }
            }

            if ($clash !== null) {
                $clashes[] = [$row->id, $clash];

                continue;
            }

            foreach ($mine as $signature) {
                $claimed[$signature] = true;
            }

            if (! $this->dryRun) {
                DB::table($table)->where('id', $row->id)->update(['branch_id' => $branchId]);
            }
            $done++;
        }

        return [$done, $clashes];
    }

    /** @return list<list<string>> the columns of each unique key on $table that includes branch_id */
    private function uniqueKeysWithBranch(string $table): array
    {
        return collect(DB::select(
            'SELECT INDEX_NAME AS i, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS c
             FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND NON_UNIQUE = 0
             GROUP BY INDEX_NAME',
            [DB::getDatabaseName(), $table],
        ))
            ->map(fn ($r) => explode(',', $r->c))
            ->filter(fn (array $columns) => in_array('branch_id', $columns, true))
            ->values()
            ->all();
    }

    /** Every table carrying both branch_id and tenant_id, from the database itself. */
    private function branchTables(): array
    {
        $schema = DB::getDatabaseName();

        return collect(DB::select(
            'SELECT b.TABLE_NAME AS t FROM information_schema.COLUMNS b
             JOIN information_schema.COLUMNS t ON t.TABLE_SCHEMA = b.TABLE_SCHEMA AND t.TABLE_NAME = b.TABLE_NAME AND t.COLUMN_NAME = ?
             JOIN information_schema.TABLES x ON x.TABLE_SCHEMA = b.TABLE_SCHEMA AND x.TABLE_NAME = b.TABLE_NAME AND x.TABLE_TYPE = ?
             WHERE b.TABLE_SCHEMA = ? AND b.COLUMN_NAME = ?
             ORDER BY b.TABLE_NAME',
            ['tenant_id', 'BASE TABLE', $schema, 'branch_id'],
        ))->pluck('t')->all();
    }

    private function migrationsAreUpToDate(Migrator $migrator): bool
    {
        try {
            $ran = $migrator->getRepository()->getRan();
        } catch (Throwable $e) {
            $this->error('Cannot read the migrations table: '.$e->getMessage());

            return false;
        }

        $pending = collect($migrator->getMigrationFiles(database_path('migrations')))->keys()->diff($ran);

        if ($pending->isEmpty()) {
            return true;
        }

        $this->error("{$pending->count()} migration(s) have not run yet. Run \"php artisan migrate --force\" first.");
        foreach ($pending->take(10) as $name) {
            $this->line("  {$name}");
        }

        return false;
    }
}
