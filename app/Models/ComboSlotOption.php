<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A variant that can fill a slot. price_delta charges extra for an upgrade,
 * e.g. a large drink inside a regular-sized combo.
 */
class ComboSlotOption extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'combo_slot_id', 'menu_item_variant_id', 'price_delta', 'sort_order'];

    protected function casts(): array
    {
        return ['price_delta' => 'integer', 'sort_order' => 'integer'];
    }

    public function slot(): BelongsTo
    {
        return $this->belongsTo(ComboSlot::class, 'combo_slot_id');
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(MenuItemVariant::class, 'menu_item_variant_id');
    }
}
