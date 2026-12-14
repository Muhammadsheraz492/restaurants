<?php

namespace Database\Factories;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Database\QueryException;
use RuntimeException;

/**
 * Generates a large, relational historical dataset from the current schema.
 *
 * This is deliberately schema-driven. The application has many tables and
 * most of them do not have an Eloquent model factory, so a collection of
 * model factories would never cover the whole system. This factory reads the
 * columns, indexes and foreign keys from the database, inserts parent tables
 * first, and tops every business table up to the requested row count.
 */
class FiveYearSystemFactory
{
    /** Tables managed by Laravel or authentication infrastructure. */
    public const SYSTEM_TABLES = [
        'cache',
        'cache_locks',
        'failed_jobs',
        'job_batches',
        'jobs',
        'migrations',
        'model_has_permissions',
        'model_has_roles',
        'password_reset_tokens',
        'personal_access_tokens',
        'role_has_permissions',
        'sessions',
        'super_admins',
    ];

    private array $metadata = [];
    private array $tables = [];
    private array $targetIds = [];
    private string $runKey;
    private string $passwordHash;
    private Carbon $start;
    private Carbon $end;

    /** @var callable|null */
    private $progress;

    public function __construct(
        private readonly int $targetRows = 2000,
        private readonly int $years = 5,
    ) {
        if ($this->targetRows < 1) {
            throw new RuntimeException('The requested row count must be at least 1.');
        }

        if ($this->years < 1) {
            throw new RuntimeException('The requested history must be at least 1 year.');
        }

        $this->runKey = Str::lower(Str::random(8));
        $this->passwordHash = '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC6bC0Q7bM5Z1M7vCqW';
        $this->start = now()->subYears($this->years)->startOfDay();
        $this->end = now()->endOfDay();
    }

    /**
     * @return array<string, array{before:int, inserted:int, after:int, target:int}>
     */
    public function generate(string $tenantSlug, array $only = [], array $extraExcluded = [], ?callable $progress = null): array
    {
        $this->progress = $progress;
        DB::disableQueryLog();

        $tenant = DB::table('tenants')->where('slug', $tenantSlug)->first();
        if (!$tenant) {
            throw new RuntimeException("Tenant '{$tenantSlug}' was not found.");
        }

        $this->targetIds['tenants'] = (int) $tenant->id;
        $this->loadMetadata($only, $extraExcluded);
        $this->loadForeignKeyOrder();

        $results = [];
        foreach ($this->tables as $table) {
            $before = $this->rowCount($table);
            $target = $this->targetRows;
            $needed = max(0, $target - $before);
            $inserted = 0;

            if ($needed > 0) {
                $inserted = $this->fillTable($table, $needed, $before);
            }

            $after = $this->rowCount($table);
            $results[$table] = [
                'before' => $before,
                'inserted' => $inserted,
                'after' => $after,
                'target' => $target,
            ];

            ($this->progress) && ($this->progress)($table, $before, $inserted, $after, $target);
        }

        return $results;
    }

    /** @return list<string> */
    public function excludedTables(): array
    {
        return self::SYSTEM_TABLES;
    }

    private function loadMetadata(array $only, array $extraExcluded): void
    {
        $only = array_values(array_filter(array_map('strval', $only)));
        $excluded = array_values(array_unique(array_merge(self::SYSTEM_TABLES, $extraExcluded)));

        $available = collect(Schema::getTables())
            ->pluck('name')
            ->map(static fn ($name): string => (string) $name)
            ->filter(static fn (string $name): bool => !in_array($name, $excluded, true))
            ->when($only !== [], static fn ($items) => $items->filter(static fn (string $name): bool => in_array($name, $only, true)))
            ->values()
            ->all();

        $this->tables = $available;
        $availableSet = array_fill_keys($available, true);

        foreach ($available as $table) {
            $columns = Schema::getColumns($table);
            $indexes = Schema::getIndexes($table);
            $foreignKeys = Schema::getForeignKeys($table);

            $primaryColumns = collect($indexes)
                ->filter(static fn (array $index): bool => (bool) ($index['primary'] ?? false))
                ->flatMap(static fn (array $index): array => $index['columns'] ?? [])
                ->values()
                ->all();

            $uniqueIndexes = collect($indexes)
                ->filter(static fn (array $index): bool => (bool) ($index['unique'] ?? false) || (bool) ($index['primary'] ?? false))
                ->map(static fn (array $index): array => array_values($index['columns'] ?? []))
                ->filter(static fn (array $columns): bool => $columns !== [])
                ->values()
                ->all();

            $foreignByColumn = [];
            foreach ($foreignKeys as $foreignKey) {
                $sourceColumns = $foreignKey['columns'] ?? [];
                $targetColumns = $foreignKey['foreign_columns'] ?? [];
                if (count($sourceColumns) !== 1 || count($targetColumns) !== 1) {
                    continue;
                }

                $sourceColumn = (string) $sourceColumns[0];
                $foreignByColumn[$sourceColumn] = [
                    'table' => (string) $foreignKey['foreign_table'],
                    'column' => (string) $targetColumns[0],
                ];
            }

            $this->metadata[$table] = [
                'columns' => $columns,
                'primary' => $primaryColumns,
                'unique' => $uniqueIndexes,
                'foreign' => $foreignByColumn,
                'hasTenant' => collect($columns)->contains(static fn (array $column): bool => $column['name'] === 'tenant_id'),
                'included' => $availableSet,
            ];
        }
    }

    private function loadForeignKeyOrder(): void
    {
        $edges = array_fill_keys($this->tables, []);
        $incoming = array_fill_keys($this->tables, 0);

        foreach ($this->tables as $table) {
            foreach ($this->metadata[$table]['foreign'] as $foreign) {
                $parent = $foreign['table'];
                if ($parent === $table || !isset($incoming[$parent])) {
                    continue;
                }

                if (!isset($edges[$parent][$table])) {
                    $edges[$parent][$table] = true;
                    $incoming[$table]++;
                }
            }
        }

        $queue = array_values(array_filter($this->tables, static fn (string $table): bool => $incoming[$table] === 0));
        sort($queue);
        $ordered = [];

        while ($queue !== []) {
            $table = array_shift($queue);
            $ordered[] = $table;

            foreach (array_keys($edges[$table]) as $child) {
                $incoming[$child]--;
                if ($incoming[$child] === 0) {
                    $queue[] = $child;
                }
            }
            sort($queue);
        }

        // Cyclic/self-referencing tables can still be inserted using existing
        // parent rows. Keep them at the end rather than silently omitting them.
        foreach ($this->tables as $table) {
            if (!in_array($table, $ordered, true)) {
                $ordered[] = $table;
            }
        }

        $this->tables = $ordered;
    }

    private function rowCount(string $table): int
    {
        $query = DB::table($table);
        if ($this->metadata[$table]['hasTenant']) {
            $query->where('tenant_id', $this->targetIds['tenants']);
        }

        return (int) $query->count();
    }

    private function fillTable(string $table, int $needed, int $offset): int
    {
        $inserted = 0;
        $batchSize = 250;

        while ($inserted < $needed) {
            $take = min($batchSize, $needed - $inserted);
            $rows = [];

            for ($index = 0; $index < $take; $index++) {
                $rows[] = $this->makeRow($table, $offset + $inserted + $index);
            }

            try {
                DB::table($table)->insert($rows);
            } catch (\Throwable $exception) {
                if ($this->isDuplicateKey($exception)) {
                    foreach ($rows as $rowOffset => $row) {
                        $candidateIndex = $offset + $inserted + $rowOffset;
                        $saved = false;

                        for ($attempt = 0; $attempt < 100; $attempt++) {
                            try {
                                $candidate = $attempt === 0 ? $row : $this->makeRow($table, $candidateIndex + $attempt);
                                $candidate = $this->resolveUniqueConflicts($table, $candidate, $candidateIndex + $attempt);
                                DB::table($table)->insert($candidate);
                                $saved = true;
                                break;
                            } catch (\Throwable $retryException) {
                                if (!$this->isDuplicateKey($retryException)) {
                                    throw new RuntimeException(
                                        "Could not generate rows for '{$table}' at row {$candidateIndex}: ".$retryException->getMessage(),
                                        (int) $retryException->getCode(),
                                        $retryException,
                                    );
                                }
                            }
                        }

                        if (!$saved) {
                            throw new RuntimeException("Could not find a unique relational row for '{$table}' near row {$candidateIndex}.");
                        }
                    }

                    $inserted += $take;
                    continue;
                }

                throw new RuntimeException(
                    "Could not generate rows for '{$table}' at row ".($offset + $inserted).': '.$exception->getMessage(),
                    (int) $exception->getCode(),
                    $exception,
                );
            }

            $inserted += $take;
        }

        return $inserted;
    }

    private function isDuplicateKey(\Throwable $exception): bool
    {
        return $exception instanceof QueryException
            && ((string) $exception->getCode() === '23000' || (int) $exception->errorInfo[1] === 1062);
    }

    /**
     * A batch can contain a duplicate against rows that were already in the
     * table. Resolve that row before retrying it. This matters for pivot tables
     * such as tenant_modules, where the unique key is a pair of foreign keys.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function resolveUniqueConflicts(string $table, array $row, int $rowIndex): array
    {
        foreach ($this->metadata[$table]['unique'] as $uniqueColumns) {
            $uniqueColumns = array_values(array_filter($uniqueColumns, static fn (string $column): bool => array_key_exists($column, $row)));
            if ($uniqueColumns === [] || !$this->uniqueRowExists($table, $uniqueColumns, $row)) {
                continue;
            }

            $changed = false;
            foreach ($uniqueColumns as $uniqueColumn) {
                $foreign = $this->metadata[$table]['foreign'][$uniqueColumn] ?? null;
                if (!$foreign) {
                    continue;
                }

                $pool = $this->foreignPool($table, $uniqueColumn, $foreign, $rowIndex);
                foreach ($pool as $candidate) {
                    $trial = $row;
                    $trial[$uniqueColumn] = $candidate;
                    if (!$this->uniqueRowExists($table, $uniqueColumns, $trial)) {
                        $row = $trial;
                        $changed = true;
                        break 2;
                    }
                }
            }

            if (!$changed) {
                foreach ($uniqueColumns as $uniqueColumn) {
                    if ($uniqueColumn === 'tenant_id' || !array_key_exists($uniqueColumn, $row)) {
                        continue;
                    }

                    $column = collect($this->metadata[$table]['columns'])->firstWhere('name', $uniqueColumn);
                    if (!$column) {
                        continue;
                    }

                    $typeName = strtolower((string) ($column['type_name'] ?? ''));
                    if (in_array($typeName, ['tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint', 'decimal', 'numeric', 'float', 'double', 'real', 'bit'], true)) {
                        $row[$uniqueColumn] = $this->numericValue($table, $uniqueColumn, $typeName, $rowIndex + 1);
                    } else {
                        $row[$uniqueColumn] = $this->stringValue($table, $column, $rowIndex + 1);
                    }
                }
            }

            if ($this->uniqueRowExists($table, $uniqueColumns, $row)) {
                $key = implode(', ', $uniqueColumns);
                throw new RuntimeException("Could not resolve a unique key for '{$table}' ({$key}).");
            }
        }

        return $row;
    }

    private function uniqueRowExists(string $table, array $columns, array $row): bool
    {
        $query = DB::table($table);
        foreach ($columns as $column) {
            if (!array_key_exists($column, $row)) {
                return false;
            }

            $value = $row[$column];
            $value === null ? $query->whereNull($column) : $query->where($column, $value);
        }

        return $query->exists();
    }

    /** @return array<string, mixed> */
    private function makeRow(string $table, int $rowIndex): array
    {
        $row = [];
        $meta = $this->metadata[$table];

        foreach ($meta['columns'] as $column) {
            $name = (string) $column['name'];

            if ((bool) ($column['auto_increment'] ?? false)) {
                continue;
            }

            $row[$name] = $this->valueForColumn($table, $column, $rowIndex);
        }

        return $row;
    }

    private function valueForColumn(string $table, array $column, int $rowIndex): mixed
    {
        $name = (string) $column['name'];
        $typeName = strtolower((string) ($column['type_name'] ?? ''));
        $type = strtolower((string) ($column['type'] ?? ''));
        $nullable = (bool) ($column['nullable'] ?? false);
        $foreign = $this->metadata[$table]['foreign'][$name] ?? null;

        if ($name === 'tenant_id' && isset($this->targetIds['tenants'])) {
            return $this->targetIds['tenants'];
        }

        if ($foreign) {
            $pool = $this->foreignPool($table, $name, $foreign, $rowIndex);
            if ($pool !== []) {
                return $pool[$rowIndex % count($pool)];
            }

            if ($nullable) {
                return null;
            }

            throw new RuntimeException("No referenced rows exist for {$table}.{$name} -> {$foreign['table']}.{$foreign['column']}.");
        }

        if ($name === 'id' && !$column['auto_increment']) {
            return $this->keyValue($typeName, $rowIndex, $table, $name);
        }

        if ($typeName === 'enum' || str_starts_with($type, 'enum(')) {
            return $this->enumValue($type, $name, $table, $rowIndex);
        }

        if (in_array($typeName, ['timestamp', 'datetime', 'date'], true) || str_contains($name, '_at') || in_array($name, ['date', 'issued', 'paid'], true)) {
            return $this->dateValue($typeName, $rowIndex);
        }

        if ($typeName === 'time') {
            return sprintf('%02d:%02d:%02d', $rowIndex % 24, ($rowIndex * 7) % 60, ($rowIndex * 13) % 60);
        }

        if (in_array($typeName, ['json'], true)) {
            return json_encode(['source' => 'five-year-factory', 'row' => $rowIndex], JSON_THROW_ON_ERROR);
        }

        if (in_array($typeName, ['tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint', 'decimal', 'numeric', 'float', 'double', 'real', 'bit'], true)) {
            if ($typeName === 'tinyint' && str_contains($type, 'tinyint(1)')) {
                return $rowIndex % 5 === 0 ? 0 : 1;
            }

            return $this->numericValue($table, $name, $typeName, $rowIndex);
        }

        if (in_array($typeName, ['binary', 'varbinary', 'blob', 'tinyblob', 'mediumblob', 'longblob'], true)) {
            return $nullable ? null : Str::random(32);
        }

        if ($name === 'password') {
            return $this->passwordHash;
        }

        return $this->stringValue($table, $column, $rowIndex);
    }

    private function foreignPool(string $sourceTable, string $sourceColumn, array $foreign, int $rowIndex): array
    {
        $targetTable = $foreign['table'];
        $targetColumn = $foreign['column'];
        if (!isset($this->metadata[$targetTable])) {
            return [];
        }

        $query = DB::table($targetTable)->whereNotNull($targetColumn);
        if ($this->metadata[$targetTable]['hasTenant'] && $sourceColumn !== 'tenant_id') {
            $query->where('tenant_id', $this->targetIds['tenants']);
        }

        return $query
            ->orderBy($targetColumn)
            ->pluck($targetColumn)
            ->filter(static fn ($value): bool => $value !== null)
            ->values()
            ->all();
    }

    private function keyValue(string $typeName, int $rowIndex, string $table, string $column): mixed
    {
        if (in_array($typeName, ['char', 'varchar', 'binary', 'varbinary'], true)) {
            return (string) Str::uuid();
        }

        return $this->numericValue($table, $column, $typeName, $rowIndex);
    }

    private function dateValue(string $typeName, int $rowIndex): string
    {
        $span = max(1, $this->start->diffInSeconds($this->end));
        $seconds = ($rowIndex * 7919) % $span;
        $date = $this->start->copy()->addSeconds($seconds);

        return match ($typeName) {
            'date' => $date->toDateString(),
            default => $date->format('Y-m-d H:i:s'),
        };
    }

    private function numericValue(string $table, string $name, string $typeName, int $rowIndex): int|float
    {
        $lower = strtolower($name);

        if (str_starts_with($lower, 'is_') || str_starts_with($lower, 'has_') || str_starts_with($lower, 'allow_') || $lower === 'active' || $lower === 'enabled') {
            return $rowIndex % 5 === 0 ? 0 : 1;
        }

        if (str_contains($lower, 'latitude')) {
            return 24.8 + (($rowIndex % 100) / 1000);
        }

        if (str_contains($lower, 'longitude')) {
            return 67.0 + (($rowIndex % 100) / 1000);
        }

        if (str_contains($lower, 'percent') || str_contains($lower, 'rate')) {
            return ($rowIndex % 20) + 1;
        }

        if (str_contains($lower, 'amount') || str_contains($lower, 'price') || str_contains($lower, 'cost') || str_contains($lower, 'total') || str_contains($lower, 'salary') || str_contains($lower, 'balance') || str_contains($lower, 'debit') || str_contains($lower, 'credit') || str_contains($lower, 'fee')) {
            return 5000 + (($rowIndex % 80) * 1250);
        }

        if (str_contains($lower, 'quantity') || str_contains($lower, 'count') || str_contains($lower, 'stock') || str_contains($lower, 'points') || str_contains($lower, 'duration')) {
            return 1 + ($rowIndex % 30);
        }

        if ($this->isUniqueColumn($table, $name) || $lower === 'order_number') {
            return 100000 + $rowIndex;
        }

        if (in_array($typeName, ['decimal', 'numeric', 'float', 'double', 'real'], true)) {
            return round(1 + (($rowIndex % 1000) / 10), 2);
        }

        return 1 + ($rowIndex % 1000000);
    }

    private function stringValue(string $table, array $column, int $rowIndex): string
    {
        $name = strtolower((string) $column['name']);
        $unique = $this->isUniqueColumn($table, (string) $column['name']);
        $suffix = $this->runKey.'-'.$rowIndex;

        $value = match (true) {
            $name === 'email' || str_ends_with($name, '_email') => "history-{$suffix}@example.test",
            str_contains($name, 'phone') || str_contains($name, 'mobile') => '+92300'.str_pad((string) ($rowIndex % 10000000), 7, '0', STR_PAD_LEFT),
            $name === 'slug' || str_ends_with($name, '_slug') => Str::slug("historical-{$table}-{$suffix}"),
            $name === 'code' || str_ends_with($name, '_code') => strtoupper(substr($table, 0, 8)).'-'.strtoupper($suffix),
            str_contains($name, 'sku') => 'SKU-'.$table.'-'.$suffix,
            str_contains($name, 'number') || str_contains($name, 'reference') || str_contains($name, 'token') => strtoupper(substr($table, 0, 8)).'-'.$suffix,
            $name === 'guard_name' => 'web',
            $name === 'model_type' => 'App\\Models\\User',
            $name === 'source_type' => 'HistoricalFactory',
            $name === 'log_name' => 'historical',
            $name === 'event' => 'created',
            $name === 'currency' => 'PKR',
            $name === 'direction' => $rowIndex % 2 === 0 ? 'in' : 'out',
            $name === 'method' || $name === 'payment_method' => 'cash',
            $name === 'order_type' => 'dine_in',
            $name === 'discount_type' => 'fixed',
            $name === 'name' || str_ends_with($name, '_name') => 'Historical '.Str::headline(str_replace('_', ' ', $table)).' '.($rowIndex + 1),
            str_contains($name, 'description') => 'Historical five-year test record generated for reporting and load testing.',
            str_contains($name, 'address') => 'Historical address '.($rowIndex + 1).', Karachi',
            str_contains($name, 'note') || str_contains($name, 'reason') || str_contains($name, 'comment') => 'Historical factory record '.($rowIndex + 1),
            default => 'Historical '.$table.' '.$suffix,
        };

        if ($unique && $value === '') {
            $value = $table.'-'.$suffix;
        }

        return $this->fitString($value, (string) ($column['type'] ?? ''));
    }

    private function enumValue(string $type, string $name, string $table, int $rowIndex): string
    {
        preg_match('/^enum\\((.*)\\)$/i', $type, $matches);
        $raw = $matches[1] ?? '';
        $values = str_getcsv($raw, ',', "'");
        $values = array_values(array_filter(array_map(static fn (string $value): string => trim($value, " '\""), $values), static fn (string $value): bool => $value !== ''));

        if ($values === []) {
            return 'active';
        }

        $preferred = $this->preferredValue($table, $name, $rowIndex);
        if ($preferred !== null && in_array($preferred, $values, true)) {
            return $preferred;
        }

        return $values[$rowIndex % count($values)];
    }

    private function preferredValue(string $table, string $column, int $rowIndex): ?string
    {
        return match ($column) {
            'status' => match ($table) {
                'orders' => 'completed',
                'payments' => 'completed',
                'invoices', 'subscription_invoices' => $rowIndex % 5 === 0 ? 'paid' : 'pending',
                'subscriptions', 'tenants', 'branches', 'users' => 'active',
                'deliveries' => 'delivered',
                'purchase_orders' => 'received',
                'attendance' => 'present',
                'approvals' => 'approved',
                default => 'active',
            },
            'direction' => $rowIndex % 2 === 0 ? 'in' : 'out',
            'type' => 'general',
            default => null,
        };
    }

    private function isUniqueColumn(string $table, string $column): bool
    {
        foreach ($this->metadata[$table]['unique'] as $indexColumns) {
            if (in_array($column, $indexColumns, true)) {
                return true;
            }
        }

        return false;
    }

    private function fitString(string $value, string $type): string
    {
        if (preg_match('/^(?:var)?char\\((\\d+)\\)/i', $type, $matches)) {
            return Str::limit($value, (int) $matches[1], '');
        }

        return $value;
    }
}
