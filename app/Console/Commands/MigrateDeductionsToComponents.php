<?php

namespace App\Console\Commands;

use App\Models\Deduction;
use App\Models\EmployeeSalaryComponent;
use App\Models\SalaryComponent;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Moves the old per-employee deductions into salary components, so there is
 * one place to look for what comes off a payslip.
 *
 *   php artisan payroll:migrate-deductions --dry-run
 *   php artisan payroll:migrate-deductions
 *
 * Each deduction TYPE becomes one component per tenant ("Fine", "Loan"), and
 * each row becomes an assignment on the employee. A recurring one has no dates
 * and applies to every run; a one-off is dated to the month it was effective,
 * which is exactly how a one-off component works.
 *
 * Safe to run twice: a row that already has a matching assignment is skipped.
 */
class MigrateDeductionsToComponents extends Command
{
    protected $signature = 'payroll:migrate-deductions {--dry-run : Show what would move, change nothing}';

    protected $description = 'Copy the old employee deductions into salary components';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $deductions = Deduction::withoutGlobalScopes()
            ->where('is_active', true)
            ->orderBy('tenant_id')
            ->orderBy('employee_id')
            ->get();

        if ($deductions->isEmpty()) {
            $this->info('No active deductions to move.');

            return self::SUCCESS;
        }

        $moved = 0;
        $skipped = 0;
        $components = [];

        foreach ($deductions as $deduction) {
            $type = $deduction->type ?: 'other';
            $key = "{$deduction->tenant_id}:{$type}";

            $component = $components[$key] ??= $this->componentFor($deduction->tenant_id, $type, $dryRun);

            // A dry run has no component to hang an assignment off.
            if (! $component) {
                $this->line(sprintf(
                    'employee #%d: %s %s → new "%s" component',
                    $deduction->employee_id,
                    $type,
                    number_format($deduction->amount / 100, 2),
                    Str::headline($type),
                ));
                $moved++;

                continue;
            }

            $exists = EmployeeSalaryComponent::withoutGlobalScopes()
                ->where('employee_id', $deduction->employee_id)
                ->where('salary_component_id', $component->id)
                ->where('value', (int) $deduction->amount)
                ->exists();

            if ($exists) {
                $skipped++;

                continue;
            }

            // A one-off keeps its month; a recurring one has no dates and so
            // applies to every run, exactly as it did before.
            $from = $deduction->is_recurring ? null : optional($deduction->effective_on)->startOfMonth()?->toDateString();
            $to = $deduction->is_recurring ? null : optional($deduction->effective_on)->endOfMonth()?->toDateString();

            EmployeeSalaryComponent::create([
                'tenant_id' => $deduction->tenant_id,
                'employee_id' => $deduction->employee_id,
                'salary_component_id' => $component->id,
                'calc_type' => EmployeeSalaryComponent::CALC_FIXED,
                'value' => (int) $deduction->amount,
                'valid_from' => $from,
                'valid_to' => $to,
                'is_active' => true,
                'notes' => $deduction->description,
            ]);

            $this->line(sprintf(
                'employee #%d: %s %s → %s%s',
                $deduction->employee_id,
                $type,
                number_format($deduction->amount / 100, 2),
                $component->name,
                $deduction->is_recurring ? ' (every run)' : " ({$from} – {$to})",
            ));

            $moved++;
        }

        $this->newLine();
        $this->info($dryRun
            ? "Dry run: {$moved} deduction(s) would move, {$skipped} already there."
            : "{$moved} deduction(s) moved, {$skipped} already there.");

        if (! $dryRun && $moved > 0) {
            $this->warn('The old deductions are still in their table. Check a payslip, then they can be retired.');
        }

        return self::SUCCESS;
    }

    /** The component a deduction type maps to, made on first use. */
    protected function componentFor(int $tenantId, string $type, bool $dryRun): ?SalaryComponent
    {
        if ($dryRun) {
            return null;
        }

        $name = Str::headline($type);

        return SalaryComponent::withoutGlobalScopes()->firstOrCreate(
            ['tenant_id' => $tenantId, 'code' => Str::upper(Str::slug($type, '_'))],
            [
                'name' => $name,
                'type' => SalaryComponent::TYPE_DEDUCTION,
                'category' => in_array($type, ['fine', 'loan'], true) ? $type : 'other',
                'is_active' => true,
                'description' => 'Moved from the old deductions screen',
            ],
        );
    }
}
