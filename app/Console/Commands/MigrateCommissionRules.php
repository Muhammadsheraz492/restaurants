<?php

namespace App\Console\Commands;

use App\Models\CommissionRule;
use App\Models\SalaryStructure;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Moves the single commission rule that used to live on a salary structure
 * into the commission_rules table, where an employee can hold several.
 *
 * Run this BEFORE the migration that drops the old columns:
 *
 *   php artisan commissions:migrate-rules --dry-run
 *   php artisan commissions:migrate-rules
 *   php artisan migrate
 *
 * Safe to run twice: an employee who already has a rule for that basis is
 * skipped rather than duplicated.
 */
class MigrateCommissionRules extends Command
{
    protected $signature = 'commissions:migrate-rules {--dry-run : Show what would move, change nothing}';

    protected $description = 'Copy each salary structure\'s commission rule into the commission rules table';

    public function handle(): int
    {
        if (! Schema::hasColumn('salary_structures', 'commission_basis')) {
            $this->info('The old commission columns are already gone — nothing to do.');

            return self::SUCCESS;
        }

        $dryRun = (bool) $this->option('dry-run');

        // Read raw: the model no longer knows about these columns.
        $structures = DB::table('salary_structures')
            ->whereNotNull('commission_basis')
            ->whereIn('salary_type', [SalaryStructure::SALARY_HYBRID, SalaryStructure::SALARY_COMMISSION])
            ->orderBy('employee_id')
            ->orderByDesc('effective_from')
            ->get();

        $moved = 0;
        $skipped = 0;
        $dropped = 0;
        $seen = [];

        foreach ($structures as $s) {
            // Only the newest structure per employee carries the live rule; an
            // older one is a superseded rate and would just duplicate it.
            if (isset($seen[$s->employee_id])) {
                $skipped++;

                continue;
            }
            $seen[$s->employee_id] = true;

            // "custom" never earned anything — no event ever matched it — so
            // there is no rule worth carrying over.
            if ($s->commission_basis === 'custom') {
                $this->warn("employee #{$s->employee_id}: basis \"custom\" cannot earn — give them a real rule.");
                $dropped++;

                continue;
            }

            $exists = CommissionRule::withoutGlobalScopes()
                ->where('employee_id', $s->employee_id)
                ->where('basis', $s->commission_basis)
                ->whereNull('category_id')
                ->exists();

            if ($exists) {
                $skipped++;

                continue;
            }

            $this->line(sprintf(
                'employee #%d: %s %s → rule',
                $s->employee_id,
                $s->commission_basis,
                $s->commission_type === CommissionRule::RATE_PERCENTAGE ? "{$s->commission_rate}%" : (int) $s->commission_rate.' paisa',
            ));

            if (! $dryRun) {
                CommissionRule::create([
                    'tenant_id' => $s->tenant_id,
                    'employee_id' => $s->employee_id,
                    'basis' => $s->commission_basis,
                    'rate_type' => $s->commission_type ?: CommissionRule::RATE_PER_UNIT,
                    'rate' => (int) $s->commission_rate,
                    'valid_from' => $s->effective_from,
                    'is_active' => true,
                ]);
            }

            $moved++;
        }

        $this->newLine();
        $this->info($dryRun
            ? "Dry run: {$moved} rule(s) would move, {$skipped} skipped, {$dropped} unusable."
            : "{$moved} rule(s) moved, {$skipped} skipped, {$dropped} unusable.");

        if ($dropped > 0) {
            $this->warn('Employees on "custom" earn nothing until they are given a real rule.');
        }

        return self::SUCCESS;
    }
}
