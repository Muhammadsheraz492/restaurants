<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Their SKU mapped to our variant. Without a mapping an incoming line cannot be
 * priced, costed or deducted from stock, so ingestion rejects it rather than
 * guessing.
 */
class AggregatorSku extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'aggregator_id', 'external_sku', 'external_name', 'menu_item_variant_id'];

    public function aggregator(): BelongsTo
    {
        return $this->belongsTo(Aggregator::class);
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(MenuItemVariant::class, 'menu_item_variant_id');
    }
}
