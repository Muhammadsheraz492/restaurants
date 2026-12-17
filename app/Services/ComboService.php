<?php

namespace App\Services;

use App\Models\Combo;
use App\Models\ComboSlot;
use App\Models\ComboSlotOption;
use App\Support\Money;
use RuntimeException;

/**
 * Resolves a combo at sale time (req Phase 8).
 *
 * A combo sells for one fixed price but is stored as one order line PER chosen
 * component, so each component still resolves its own recipe — food cost and
 * stock deduction stay exactly as accurate as they are for à-la-carte items.
 * The fixed price is shared across those lines with Money::allocate(), weighted
 * by each component's normal price, so the lines always add back up to the
 * combo price with no paisa lost and the cheap component is not made to look
 * free.
 *
 * Upgrades (a large drink in a regular combo) carry a price_delta which is
 * added on top of the fixed price before allocation.
 */
class ComboService
{
    /**
     * Turn a chosen combo into order-line payloads for OrderService::syncItems.
     *
     * @param  list<array{combo_slot_id:int, menu_item_variant_id:int, quantity?:int}>  $choices
     * @return list<array<string, mixed>>
     */
    public function buildLines(Combo $combo, array $choices, int $quantity = 1): array
    {
        $combo->loadMissing('slots.options');
        $this->assertChoicesValid($combo, $choices);

        $components = [];
        $weights = [];
        $upgrades = 0;

        foreach ($choices as $choice) {
            $option = $this->findOption($combo, $choice);
            $variant = $option->variant;

            if (! $variant) {
                throw new RuntimeException('That combo option is no longer on the menu.');
            }

            // A slot can yield more than one of whatever is chosen — a 2-person
            // deal is one "Pizza" slot with a quantity of 2.
            $slotQty = max(1, (int) ($option->slot->quantity ?? 1));

            $components[] = ['variant' => $variant, 'option' => $option, 'slot_qty' => $slotQty];
            // Weight by the component's own menu price so allocation is fair;
            // a zero-priced component still gets a weight of 1 so it cannot be
            // starved of its share. Two of an item carry twice the weight.
            $weights[] = max(1, (int) $variant->price->paisa) * $slotQty;
            $upgrades += (int) $option->price_delta * $slotQty;
        }

        if ($components === []) {
            throw new RuntimeException('Choose at least one component for this combo.');
        }

        $total = max(0, (int) $combo->price + $upgrades);
        $shares = array_map(
            fn ($share) => $share instanceof Money ? $share->paisa : (int) $share,
            Money::fromPaisa($total)->allocate($weights),
        );
        $shares = $this->evenOutShares($shares, array_column($components, 'slot_qty'));

        $key = (string) \Illuminate\Support\Str::uuid();
        $lines = [];

        foreach ($components as $i => $component) {
            $slotQty = $component['slot_qty'];
            $sharePaisa = $shares[$i];

            $lines[] = [
                'variant_id' => $component['variant']->id,
                'quantity' => $quantity * $slotQty,
                'modifiers' => [],
                // The share IS the line's price: the till must not re-apply the
                // à-la-carte price to a component sold inside a deal. The share
                // covers the whole slot, so divide it across the units.
                'unit_price_override' => intdiv($sharePaisa, $slotQty),
                'combo_id' => $combo->id,
                'combo_line_key' => $key,
                'name_prefix' => $combo->name,
                // The till names a part from its menu, which does not list an
                // item switched off there; this is its fallback.
                'part_name' => trim(($component['variant']->menuItem?->name ?? 'Item').' ('.$component['variant']->name.')'),
            ];
        }

        return $lines;
    }

    /**
     * A slot of N units is priced per unit (share / N), so a share that does
     * not divide by N loses paisa and the deal no longer adds up to its price
     * ("3 Zinger Shawarma" in a Rs 1,140 deal came to Rs 1,139.98). Trim each
     * such share to a multiple of N and give the trimmed paisa to a part that
     * can take them whole: a single unit if there is one, else any part whose
     * unit count divides what is left.
     *
     * @param  list<int>  $shares  paisa per component
     * @param  list<int>  $qtys  units per component
     * @return list<int>
     */
    protected function evenOutShares(array $shares, array $qtys): array
    {
        $carry = 0;
        foreach ($shares as $i => $share) {
            $carry += $share % $qtys[$i];
            $shares[$i] = $share - $share % $qtys[$i];
        }

        // Largest unit count last: single units soak up any remainder first.
        $order = array_keys($qtys);
        usort($order, fn ($a, $b) => $qtys[$a] <=> $qtys[$b] ?: $shares[$b] <=> $shares[$a]);

        foreach ($order as $i) {
            if ($carry === 0) {
                break;
            }
            $give = $carry - $carry % $qtys[$i];
            $shares[$i] += $give;
            $carry -= $give;
        }

        // Only left over when every part is multi-unit and no split is exact
        // (e.g. an odd price across pairs): the order's rounding covers it.
        return $shares;
    }

    /** Every slot's min/max must be respected, and options must belong to it. */
    protected function assertChoicesValid(Combo $combo, array $choices): void
    {
        $bySlot = [];
        foreach ($choices as $choice) {
            $bySlot[(int) $choice['combo_slot_id']][] = $choice;
        }

        foreach ($combo->slots as $slot) {
            $count = count($bySlot[$slot->id] ?? []);

            if ($count < (int) $slot->min_choices) {
                throw new RuntimeException("Choose at least {$slot->min_choices} from \"{$slot->name}\".");
            }

            if ($count > (int) $slot->max_choices) {
                throw new RuntimeException("Choose at most {$slot->max_choices} from \"{$slot->name}\".");
            }
        }

        $slotIds = $combo->slots->pluck('id')->all();
        foreach (array_keys($bySlot) as $slotId) {
            if (! in_array($slotId, $slotIds, true)) {
                throw new RuntimeException('That choice does not belong to this combo.');
            }
        }
    }

    protected function findOption(Combo $combo, array $choice): ComboSlotOption
    {
        /** @var ComboSlot|null $slot */
        $slot = $combo->slots->firstWhere('id', (int) $choice['combo_slot_id']);

        if (! $slot) {
            throw new RuntimeException('Unknown combo slot.');
        }

        $option = $slot->options->firstWhere('menu_item_variant_id', (int) $choice['menu_item_variant_id']);

        if (! $option) {
            throw new RuntimeException("That option is not available in \"{$slot->name}\".");
        }

        return $option;
    }
}
