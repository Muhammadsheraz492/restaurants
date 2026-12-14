<?php

namespace App\Services;

use App\Models\MenuItemVariant;
use App\Models\Recipe;

/**
 * Computes food cost from a recipe's lines. Each line contributes
 * quantity_base × cost_per_base_unit, inflated by its waste %. Costs are in
 * paisa (inventory cost_per_base_unit is paisa per base unit).
 */
class RecipeCostService
{
    /** Food cost of a recipe in paisa (rounded). */
    public function costForRecipe(?Recipe $recipe): int
    {
        if (! $recipe) {
            return 0;
        }

        $recipe->loadMissing('lines.inventoryItem');

        $total = 0.0;
        foreach ($recipe->lines as $line) {
            $costPerBase = (float) ($line->inventoryItem->cost_per_base_unit ?? 0);
            $qty = (float) $line->quantity_base;
            $waste = 1 + ((float) $line->waste_pct / 100);
            $total += $qty * $costPerBase * $waste;
        }

        return (int) round($total);
    }

    /** Food cost of a variant (its attached recipe) in paisa. */
    public function costForVariant(MenuItemVariant $variant): int
    {
        return $this->costForRecipe($variant->recipe);
    }

    /**
     * Food cost as a percentage of price. Null when price is 0 (can't divide).
     */
    public function foodCostPercent(int $costPaisa, int $pricePaisa): ?float
    {
        if ($pricePaisa <= 0) {
            return null;
        }

        return round($costPaisa / $pricePaisa * 100, 2);
    }
}
