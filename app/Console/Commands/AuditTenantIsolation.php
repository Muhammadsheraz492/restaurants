<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Cross-tenant leakage audit (req Phase 11 hardening).
 *
 * Checks the two ways a tenant's data can leak in this codebase:
 *
 *   1. A table with a tenant_id column whose model does NOT use BelongsToTenant
 *      — every read would then be unscoped.
 *   2. An `exists:` / `unique:` validation rule that is not tenant-scoped.
 *      Laravel's exists rule queries the table directly and BYPASSES the
 *      Eloquent global scope, so an unscoped rule lets one tenant reference
 *      another's row. This bit us for real in Phase 2.
 *
 * Reports rather than fixes: the point is a checklist a human signs off.
 */
class AuditTenantIsolation extends Command
{
    protected $signature = 'audit:tenant-isolation';

    protected $description = 'Report models and validation rules that could leak data across tenants';

    public function handle(): int
    {
        $problems = 0;
        $problems += $this->auditModels();
        $problems += $this->auditValidationRules();

        if ($problems === 0) {
            $this->info('No cross-tenant isolation problems found.');

            return self::SUCCESS;
        }

        $this->warn("{$problems} potential isolation problem(s) found — review each one.");

        return self::FAILURE;
    }

    /** Every tenant-owned table should have a model using BelongsToTenant. */
    protected function auditModels(): int
    {
        $this->line('');
        $this->info('Models on tenant-owned tables');

        $problems = 0;
        $rows = [];

        foreach (File::files(app_path('Models')) as $file) {
            $class = 'App\\Models\\'.$file->getFilenameWithoutExtension();

            if (! class_exists($class)) {
                continue;
            }

            $model = new $class;
            $table = $model->getTable();

            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'tenant_id')) {
                continue;
            }

            $usesTrait = in_array(\App\Models\Concerns\BelongsToTenant::class, class_uses_recursive($class), true);

            if (! $usesTrait) {
                $rows[] = [$class, $table, 'MISSING BelongsToTenant'];
                $problems++;
            }
        }

        if ($rows) {
            $this->table(['Model', 'Table', 'Problem'], $rows);
        } else {
            $this->line('  All tenant-owned tables are scoped.');
        }

        return $problems;
    }

    /**
     * Find `exists:` / `unique:` rules written as a plain string, which cannot
     * carry a tenant condition. Rule::exists(...)->where('tenant_id', ...) is
     * the safe form.
     */
    protected function auditValidationRules(): int
    {
        $this->line('');
        $this->info('Validation rules that bypass the tenant scope');

        $problems = 0;
        $rows = [];

        foreach (File::allFiles(app_path('Http/Controllers')) as $file) {
            $contents = File::get($file->getPathname());

            foreach (preg_split('/\R/', $contents) as $i => $line) {
                if (! preg_match("/'(exists|unique):([a-z_]+)/", $line, $m)) {
                    continue;
                }

                // Only tenant-OWNED tables can leak. Platform-global tables
                // (plans, tenants, users of the super-admin guard) have no
                // tenant_id, so a plain rule against them is correct — flagging
                // them would train people to ignore this report.
                $table = $m[2];

                if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'tenant_id')) {
                    continue;
                }

                // A plain string rule has no way to add a tenant condition.
                $rows[] = [
                    Str::after($file->getPathname(), app_path().DIRECTORY_SEPARATOR),
                    $i + 1,
                    trim($m[0]).'…',
                ];
                $problems++;
            }
        }

        if ($rows) {
            $this->table(['File', 'Line', 'Rule'], $rows);
            $this->line('  Use Rule::exists(table, column)->where(\'tenant_id\', $tenantId) instead.');
        } else {
            $this->line('  All exists/unique rules are tenant-scoped.');
        }

        return $problems;
    }
}
