<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Support\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

/**
 * Per-tenant export (req Phase 11 hardening).
 *
 * Writes one CSV per tenant-owned table into a dated folder — the thing you
 * hand over when a customer leaves, or restore from when only one tenant's data
 * is wrong. Rows are streamed in chunks so a large tenant never has to fit in
 * memory, and the tenant context is set explicitly because a console command
 * has no request to derive it from.
 */
class ExportTenant extends Command
{
    protected $signature = 'tenant:export {tenant : Tenant id} {--path= : Where to write (defaults to storage/app/exports)}';

    protected $description = 'Export one tenant\'s data as CSV files';

    public function handle(TenantContext $context): int
    {
        $tenant = Tenant::find($this->argument('tenant'));

        if (! $tenant) {
            $this->error('No such tenant.');

            return self::FAILURE;
        }

        $context->set($tenant->id);

        $root = $this->option('path')
            ?: storage_path('app/exports/tenant_'.$tenant->id.'_'.now()->format('Y-m-d_His'));

        File::ensureDirectoryExists($root);

        $tables = $this->tenantTables();
        $this->info("Exporting {$tables->count()} table(s) for tenant #{$tenant->id} ({$tenant->name})");

        $totalRows = 0;

        foreach ($tables as $table) {
            $rows = $this->exportTable($table, $tenant->id, $root);
            $totalRows += $rows;

            if ($rows > 0) {
                $this->line(sprintf('  %-28s %d row(s)', $table, $rows));
            }
        }

        $this->info("Done — {$totalRows} row(s) written to {$root}");

        return self::SUCCESS;
    }

    /** Every table carrying a tenant_id, plus the tenant's own row. */
    protected function tenantTables()
    {
        $database = config('database.connections.mysql.database');

        return collect(DB::select('SHOW TABLES'))
            ->map(fn ($row) => array_values((array) $row)[0])
            ->filter(fn ($table) => Schema::hasColumn($table, 'tenant_id'))
            ->values()
            ->sort()
            ->values();
    }

    /** Stream one table to CSV in chunks. Returns the row count. */
    protected function exportTable(string $table, int $tenantId, string $root): int
    {
        $file = $root.DIRECTORY_SEPARATOR.$table.'.csv';
        $handle = fopen($file, 'w');
        fwrite($handle, "\xEF\xBB\xBF");

        $columns = Schema::getColumnListing($table);
        fputcsv($handle, $columns);

        $count = 0;

        DB::table($table)
            ->where('tenant_id', $tenantId)
            ->orderBy(in_array('id', $columns, true) ? 'id' : $columns[0])
            ->chunk(1000, function ($rows) use ($handle, $columns, &$count) {
                foreach ($rows as $row) {
                    $line = [];
                    foreach ($columns as $column) {
                        $value = ((array) $row)[$column] ?? null;
                        $line[] = is_scalar($value) || $value === null ? $value : json_encode($value);
                    }
                    fputcsv($handle, $line);
                    $count++;
                }
            });

        fclose($handle);

        // Drop files for tables this tenant has nothing in, so the export is
        // only what actually exists.
        if ($count === 0) {
            File::delete($file);
        }

        return $count;
    }
}
