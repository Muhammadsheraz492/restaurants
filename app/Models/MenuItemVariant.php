<?php

namespace App\Models;

use App\Casts\MoneyCast;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphOne;

class MenuItemVariant extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'menu_item_id',
        'name',
        'price',
        'sku',
        'is_default',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'price' => MoneyCast::class,
            'is_default' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function menuItem(): BelongsTo
    {
        return $this->belongsTo(MenuItem::class);
    }

    public function recipe(): MorphOne
    {
        return $this->morphOne(Recipe::class, 'recipeable');
    }
}
