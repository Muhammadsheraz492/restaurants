<?php

namespace App\Console\Commands;

use App\Services\LedgerService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Inventory is written down in three places, and they must tell one story:
 *
 *   - the GL's Inventory account (1140),
 *   - the stock ledger — the value of every stock_movements row,
 *   - the batch layers in `stocks`, and each item's cached on_hand_base.
 *
 * Anything that moves one without the others (a movement type that posts no
 * journal, a layer drawn at a different cost than the movement booked, an
 * on-hand bumped outside StockMovementService) shows up here as a gap.
 *
 * Reports rather than fixes: which side is wrong is a judgement for whoever
 * reads it, and correcting it is a posted adjustment, not an UPDATE.
 */
class ReconcileInventory extends Command
{
    protected $signature = 'inventory:reconcile {--tenant= : Only this tenant id}';

    protected $description = 'Compare GL inventory, the stock ledger and the batch layers, per tenant and per item';

    public function handle(): int
    {
        $tenants = DB::table('tenants')
            ->when($this->option('tenant'), fn ($q, $id) => $q->where('id', $id))
            ->orderBy('id')
            ->pluck('name', 'id');

        $gaps = 0;

        foreach ($tenants as $tenantId => $name) {
            $gaps += $this->reconcile((int) $tenantId, (string) $name);
        }

        if ($gaps === 0) {
            $this->info('Inventory agrees everywhere.');

            return self::SUCCESS;
        }

        $this->warn("{$gaps} inventory gap(s) found — review each one.");

        return self::FAILURE;
    }

    protected function reconcile(int $tenantId, string $name): int
    {
        $gl = (int) DB::table('journal_entries')
            ->join('accounts', 'accounts.id', '=', 'journal_entries.account_id')
            ->where('journal_entries.tenant_id', $tenantId)
            ->where('accounts.code', LedgerService::ACC_INVENTORY)
            ->selectRaw('COALESCE(SUM(journal_entries.debit), 0) - COALESCE(SUM(journal_entries.credit), 0) as balance')
            ->value('balance');

        $ledger = (int) DB::table('stock_movements')->where('tenant_id', $tenantId)->sum('value');
        $layers = (int) DB::table('stocks')->where('tenant_id', $tenantId)->sum('total_cost');

        $this->line('');
        $this->info("Tenant {$tenantId} — {$name}");
        $this->table(['GL 1140 Inventory', 'Stock ledger value', 'Batch layer value'], [[$gl, $ledger, $layers]]);

        $gaps = ($gl !== $ledger ? 1 : 0) + ($ledger !== $layers ? 1 : 0);

        $items = DB::table('inventory_items as i')
            ->leftJoinSub(
                DB::table('stock_movements')->where('tenant_id', $tenantId)
                    ->groupBy('inventory_item_id')
                    ->selectRaw('inventory_item_id, SUM(quantity_base) as qty, SUM(value) as value'),
                'm', 'm.inventory_item_id', '=', 'i.id'
            )
            ->leftJoinSub(
                DB::table('stocks')->where('tenant_id', $tenantId)
                    ->groupBy('inventory_item_id')
                    ->selectRaw('inventory_item_id, SUM(quantity_base) as qty, SUM(total_cost) as value'),
                's', 's.inventory_item_id', '=', 'i.id'
            )
            ->where('i.tenant_id', $tenantId)
            ->orderBy('i.id')
            ->get(['i.id', 'i.name', 'i.on_hand_base', 'm.qty as ledger_qty', 'm.value as ledger_value', 's.qty as layer_qty', 's.value as layer_value']);

        $rows = [];

        foreach ($items as $item) {
            $onHand = round((float) $item->on_hand_base, 4);
            $ledgerQty = round((float) $item->ledger_qty, 4);
            $layerQty = round((float) $item->layer_qty, 4);
            $ledgerValue = (int) $item->ledger_value;
            $layerValue = (int) $item->layer_value;

            if ($onHand === $ledgerQty && $ledgerQty === $layerQty && $ledgerValue === $layerValue) {
                continue;
            }

            $rows[] = [$item->id, $item->name, $onHand, $ledgerQty, $layerQty, $ledgerValue, $layerValue];
        }

        if ($rows) {
            $this->table(['Item', 'Name', 'On hand', 'Ledger qty', 'Layer qty', 'Ledger value', 'Layer value'], $rows);
        }

        return $gaps + count($rows);
    }
}
