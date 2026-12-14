<?php

namespace App\Console\Commands;

use Database\Factories\FiveYearSystemFactory;
use Illuminate\Console\Command;
use RuntimeException;

class GenerateHistoricalData extends Command
{
    protected $signature = 'data:factory
                            {--tenant=demo : Tenant slug to receive tenant-scoped records}
                            {--rows=2000 : Minimum rows required in each business table}
                            {--years=5 : Number of historical years to distribute across}
                            {--only=* : Optional table allow-list}
                            {--exclude=* : Additional tables to skip}
                            {--force : Allow the high-volume operation in production}';

    protected $description = 'Generate relational five-year data and top up every business table to the requested row count';

    public function handle(): int
    {
        $rows = filter_var($this->option('rows'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $years = filter_var($this->option('years'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if (!$rows || !$years) {
            $this->error('The --rows and --years options must be positive integers.');
            return self::FAILURE;
        }

        if ($this->laravel->environment('production') && !$this->option('force')) {
            $this->error('This creates hundreds of thousands of test rows. Add --force only when this is intentional.');
            return self::FAILURE;
        }

        try {
            $factory = new FiveYearSystemFactory($rows, $years);
            $this->info("Generating {$years} years of data for tenant '{$this->option('tenant')}'...");

            $results = $factory->generate(
                (string) $this->option('tenant'),
                (array) $this->option('only'),
                (array) $this->option('exclude'),
                function (string $table, int $before, int $inserted, int $after, int $target): void {
                    $state = $inserted > 0 ? "+{$inserted}" : 'already full';
                    $this->line(sprintf('%-30s %6d -> %6d (%s)', $table, $before, $after, $state));
                },
            );
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());
            return self::FAILURE;
        } catch (\Throwable $exception) {
            $this->error($exception->getMessage());
            return self::FAILURE;
        }

        $belowTarget = collect($results)->filter(static fn (array $result): bool => $result['after'] < $result['target']);
        if ($belowTarget->isNotEmpty()) {
            $this->error('Generation finished with tables below the requested target: '.$belowTarget->keys()->implode(', '));
            return self::FAILURE;
        }

        $inserted = collect($results)->sum('inserted');
        $this->newLine();
        $this->info("Done. {$inserted} rows inserted across ".count($results).' business tables.');
        $this->warn('Framework/runtime/security tables were intentionally excluded: '.implode(', ', $factory->excludedTables()).'.');

        return self::SUCCESS;
    }
}
