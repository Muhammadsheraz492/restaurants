<?php

namespace App\Services;

use App\Models\Advance;
use App\Models\Employee;
use App\Models\JournalEntry;
use App\Models\Scopes\BranchScope;
use App\Models\Setting;
use App\Models\PayrollLine;
use App\Models\PayrollRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Advances and loans: issuing them, and taking them back.
 *
 * Every recovery is written into the advance's history — which payslip took
 * what, and the balance afterwards. Payroll leans on that twice:
 *
 *  - rebuilding a draft REVERSES what its old lines took, rather than
 *    working backwards from the balance, so a run that is calculated five
 *    times still only recovers one instalment;
 *  - a payslip that cannot cover its deductions turns the shortfall into a
 *    new advance instead of paying somebody a negative wage.
 */
class AdvanceService
{
    public function __construct(
        protected DocumentNumberService $numbers,
        protected LedgerService $ledger,
    ) {
    }

    /** Hand out an advance or a loan. */
    public function issue(Employee $employee, array $data): Advance
    {
        $amount = (int) $data['amount'];

        if ($amount <= 0) {
            throw new RuntimeException('An advance has to be more than zero.');
        }

        $kind = $data['kind'] ?? Advance::KIND_ADVANCE;
        $recovery = $data['recovery_type'] ?? Advance::RECOVERY_FULL;
        $instalments = max(1, (int) ($data['installments_total'] ?? 1));

        // An instalment plan divides the money; the last payslip picks up the
        // rounding, because dueFrom() never takes more than the balance.
        $instalmentAmount = $recovery === Advance::RECOVERY_INSTALMENT
            ? (int) ceil($amount / $instalments)
            : null;

        $advance = $this->numbers->locked(Advance::class, fn () => Advance::create([
            'tenant_id' => $employee->tenant_id,
            'branch_id' => $data['branch_id'] ?? $employee->branch_id,
            'employee_id' => $employee->id,
            'reference' => $this->reference($kind),
            'kind' => $kind,
            'recovery_type' => $recovery,
            'advanced_on' => $data['advanced_on'] ?? BusinessDayService::today(),
            'starts_on' => $data['starts_on'] ?? null,
            'amount' => $amount,
            'installment_amount' => $instalmentAmount,
            'installments_total' => $recovery === Advance::RECOVERY_INSTALMENT ? $instalments : 1,
            'installments_left' => $recovery === Advance::RECOVERY_INSTALMENT ? $instalments : 1,
            'recovered_amount' => 0,
            'status' => Advance::STATUS_OUTSTANDING,
            'reason' => $data['reason'] ?? null,
            'created_by' => $data['created_by'] ?? auth()->id(),
        ]));

        // Dr Advance to employee, Cr Cash — the money has left the till.
        $this->post(fn () => $this->ledger->postEmployeeAdvance(
            $advance,
            $data['payment_method'] ?? null,
            $data['created_by'] ?? auth()->id(),
        ), $advance);

        return $advance;
    }

    /**
     * What one payslip should take off this employee, oldest advance first,
     * capped at what the payslip can bear.
     *
     * @return int the total that would be recovered
     */
    public function dueFor(int $employeeId, string $asOf, int $canAfford, ?int $branchId = null): int
    {
        if ($canAfford <= 0) {
            return 0;
        }

        $taken = 0;

        foreach ($this->outstandingFor($employeeId, $branchId) as $advance) {
            if ($taken >= $canAfford) {
                break;
            }

            $taken += min($advance->dueFrom($asOf), $canAfford - $taken);
        }

        return $taken;
    }

    /**
     * Actually take the money, oldest first, recording each hit against the
     * payslip that took it.
     *
     * @return int what was really recovered
     */
    public function recoverForLine(PayrollLine $line, string $asOf): int
    {
        $wanted = (int) $line->advance_recovered;

        if ($wanted <= 0) {
            return 0;
        }

        $remaining = $wanted;

        $line->loadMissing('run');
        foreach ($this->outstandingFor($line->employee_id, $line->run?->branch_id) as $advance) {
            if ($remaining <= 0) {
                break;
            }

            $take = min($advance->dueFrom($asOf), $remaining);

            if ($take <= 0) {
                continue;
            }

            $this->apply($advance, $take, Advance::SOURCE_PAYROLL, $line->id);
            $remaining -= $take;
        }

        return $wanted - $remaining;
    }

    /** They handed the money back outside payroll. */
    public function repay(Advance $advance, int $amount, ?string $note = null): int
    {
        if ($amount <= 0) {
            throw new RuntimeException('A repayment has to be more than zero.');
        }

        if ($advance->outstanding() <= 0) {
            throw new RuntimeException('This one is already settled.');
        }

        $applied = $this->apply($advance, $amount, Advance::SOURCE_MANUAL, null, $note);

        if ($applied > 0) {
            $this->post(fn () => $this->ledger->postEmployeeRepayment($advance, $applied), $advance);
        }

        return $applied;
    }

    /** Stop chasing it. The balance stays on the row as a record. */
    public function writeOff(Advance $advance, ?string $note = null): Advance
    {
        if ($advance->status === Advance::STATUS_RECOVERED) {
            throw new RuntimeException('This one is already fully recovered.');
        }

        $remaining = $advance->outstanding();

        $advance->update([
            'status' => Advance::STATUS_WRITTEN_OFF,
            'completed_at' => now(),
            'reason' => $note ? trim(($advance->reason ? $advance->reason."\n" : '').$note) : $advance->reason,
        ]);

        if ($remaining > 0) {
            $this->post(fn () => $this->ledger->postEmployeeAdvanceWriteOff($advance, $remaining), $advance);
        }

        return $advance->fresh();
    }

    public function delete(Advance $advance, ?int $userId = null): ?string
    {
        return DB::transaction(function () use ($advance, $userId): ?string {
            $advance = Advance::query()->lockForUpdate()->findOrFail($advance->getKey());

            if ($advance->status !== Advance::STATUS_OUTSTANDING) {
                throw new RuntimeException(
                    'This advance is already settled or written off, so it cannot be deleted.',
                );
            }

            if ((int) $advance->recovered_amount > 0) {
                throw new RuntimeException(
                    'Some of this has already been recovered, so it cannot be deleted. Write it off instead.',
                );
            }

            $journalReference = $this->ledger->reverseFor(
                $advance,
                BusinessDayService::today(),
                $userId,
                "Deleted {$advance->reference}",
            );

            $advance->delete();

            return $journalReference;
        });
    }

    /**
     * Put back everything the given payslips took.
     *
     * Driven by the history rather than arithmetic: "amount minus balance"
     * cannot tell which run took what, so a rebuild could restore the wrong
     * figure and leave a phantom recovery behind.
     *
     * @param  array<int, int>  $lineIds
     */
    public function reverseForLines(array $lineIds): int
    {
        if ($lineIds === []) {
            return 0;
        }

        $returned = 0;

        $lines = PayrollLine::with('run')->whereIn('id', $lineIds)->get();
        $branchIds = $lines->pluck('run.branch_id')->filter()->unique()->values();

        $advances = Advance::whereIn('employee_id', $lines->pluck('employee_id'))
            ->whereNotNull('deduction_history')
            ->when($branchIds->isNotEmpty(), fn ($q) => $q->whereIn('branch_id', $branchIds->all()))
            ->get();

        foreach ($advances as $advance) {
            $history = $advance->deduction_history ?? [];
            $kept = [];
            $putBack = 0;
            $instalmentsBack = 0;

            foreach ($history as $entry) {
                if (in_array($entry['payroll_line_id'] ?? null, $lineIds, true)) {
                    $putBack += (int) ($entry['amount'] ?? 0);
                    $instalmentsBack += ($entry['source'] ?? null) === Advance::SOURCE_PAYROLL ? 1 : 0;

                    continue;
                }

                $kept[] = $entry;
            }

            if ($putBack <= 0) {
                continue;
            }

            $recovered = max(0, (int) $advance->recovered_amount - $putBack);

            $advance->update([
                'recovered_amount' => $recovered,
                'deduction_history' => $kept ?: null,
                'installments_left' => $advance->recovery_type === Advance::RECOVERY_INSTALMENT
                    ? min((int) $advance->installments_total, (int) $advance->installments_left + $instalmentsBack)
                    : $advance->installments_left,
                'status' => Advance::STATUS_OUTSTANDING,
                'completed_at' => null,
            ]);

            $returned += $putBack;
        }

        return $returned;
    }

    /**
     * A payslip that could not cover its deductions becomes an advance, so the
     * shortfall comes out of the next run instead of going negative.
     */
    public function carryShortfall(PayrollLine $line, PayrollRun $run, ?int $userId = null): ?Advance
    {
        $shortfall = (int) $line->deductions + (int) $line->advance_recovered - (int) $line->gross_pay;

        if ($shortfall <= 0) {
            return null;
        }

        // Runs inside the payroll approval's transaction, so the lock is let go
        // before that commits; the reference is still read under it.
        return $this->numbers->locked(Advance::class, fn () => Advance::create([
            'tenant_id' => $run->tenant_id,
            'branch_id' => $run->branch_id,
            'employee_id' => $line->employee_id,
            'reference' => $this->reference(Advance::KIND_ADVANCE),
            'kind' => Advance::KIND_ADVANCE,
            'recovery_type' => Advance::RECOVERY_FULL,
            'advanced_on' => $run->period_end,
            'amount' => $shortfall,
            'recovered_amount' => 0,
            'installments_total' => 1,
            'installments_left' => 1,
            'payroll_run_id' => $run->id,
            'status' => Advance::STATUS_OUTSTANDING,
            'reason' => "Carried from payroll {$run->number} — deductions exceeded pay",
            'created_by' => $userId,
        ]));
    }

    /**
     * Write a journal entry for something that has already happened.
     *
     * The advance itself is the record; the books follow it. A chart of
     * accounts that is not set up yet must not stop somebody being paid, so a
     * failure is logged and the money still moves — the same rule checkout
     * uses for a sale.
     */
    protected function post(callable $posting, Advance $advance): void
    {
        try {
            $posting();
        } catch (\Throwable $e) {
            Log::error('Employee advance posting failed', [
                'advance_id' => $advance->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /** Outstanding rows, oldest first: the order money is taken in. */
    protected function outstandingFor(int $employeeId, ?int $branchId = null)
    {
        return Advance::where('employee_id', $employeeId)
            ->where('status', Advance::STATUS_OUTSTANDING)
            ->when($branchId !== null, fn ($q) => $q->where(function ($branch) use ($branchId) {
                $branch->where('branch_id', $branchId)->orWhereNull('branch_id');
            }))
            ->orderBy('advanced_on')
            ->orderBy('id')
            ->get();
    }

    /** Record one recovery and close the advance once it is clear. */
    protected function apply(Advance $advance, int $amount, string $source, ?int $lineId = null, ?string $note = null): int
    {
        $applied = min($amount, $advance->outstanding());

        if ($applied <= 0) {
            return 0;
        }

        $recovered = (int) $advance->recovered_amount + $applied;
        $history = $advance->deduction_history ?? [];
        $history[] = [
            'payroll_line_id' => $lineId,
            'source' => $source,
            'amount' => $applied,
            'date' => BusinessDayService::today(),
            'balance_after' => max(0, (int) $advance->amount - $recovered),
            'note' => $note,
        ];

        $cleared = $recovered >= (int) $advance->amount;

        $advance->update([
            'recovered_amount' => $recovered,
            'deduction_history' => $history,
            'installments_left' => $advance->recovery_type === Advance::RECOVERY_INSTALMENT
                ? max(0, (int) $advance->installments_left - 1)
                : 0,
            'status' => $cleared ? Advance::STATUS_RECOVERED : Advance::STATUS_OUTSTANDING,
            'completed_at' => $cleared ? now() : null,
        ]);

        return $applied;
    }

    /**
     * ADV-0001 / LOAN-0001, numbered per tenant across every branch. A number
     * is never handed out twice, even after its advance is deleted (HR-020):
     * the next one is above the highest of
     *  - the advances that exist,
     *  - the highest ever issued (kept in settings as `sequence.<kind>`), and
     *  - any number the journal still mentions, which covers advances deleted
     *    before that high-water mark existed.
     * Callers take it inside DocumentNumberService::locked().
     */
    protected function reference(string $kind): string
    {
        $prefix = $kind === Advance::KIND_LOAN ? 'LOAN-' : 'ADV-';
        $numberIn = fn ($text) => preg_match('/'.preg_quote($prefix, '/').'(\d+)/', (string) $text, $m) ? (int) $m[1] : 0;

        $existing = Advance::withoutGlobalScope(BranchScope::class)
            ->where('kind', $kind)
            ->pluck('reference')
            ->map($numberIn)
            ->max() ?? 0;

        $journaled = JournalEntry::withoutGlobalScope(BranchScope::class)
            ->where('source_type', (new Advance)->getMorphClass())
            ->where('description', 'like', "%{$prefix}%")
            ->pluck('description')
            ->map($numberIn)
            ->max() ?? 0;

        $sequence = Setting::withoutGlobalScope(BranchScope::class)
            ->firstOrNew(['branch_id' => null, 'key' => "sequence.{$kind}"]);
        $issued = (int) ($sequence->value['last'] ?? 0);

        $next = max($existing, $journaled, $issued) + 1;
        $sequence->value = ['last' => $next];
        $sequence->save();

        return $prefix.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }
}