<?php

namespace App\Services;

use App\Models\Unit;
use App\Exceptions\UnitConversionException;

/**
 * Converts a quantity from any unit into an item's base unit
 */
class UnitConverter
{
    /** Units are read once per request; a conversion table does not change mid-sale. */
    protected array $cache = [];

    public function toBase(float $quantity, int $fromUnitId, int $baseUnitId): float
    {
        if ($fromUnitId === $baseUnitId) {
            return $quantity;
        }

        $from = $this->unit($fromUnitId);
        $target = $this->unit($baseUnitId);

        if ($from->baseId() !== $target->baseId()) {
            throw new UnitConversionException(
                "Cannot convert {$from->code} to {$target->code} — they are not measured in the same base unit."
            );
        }

        // Down to the shared base, then back up into the target.
        return $target->fromBase($from->toBase($quantity));
    }

    protected function unit(int $id): Unit
    {
        return $this->cache[$id] ??= Unit::withoutGlobalScopes()->find($id)
            ?? throw new UnitConversionException("Unit #{$id} does not exist.");
    }
}