<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MenuItem extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'category_id',
        'tax_id',
        'name',
        'description',
        'sku',
        'image',
        'linked_inventory_item_id',
        'is_active',
        'is_available',
        'allows_half_and_half',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'is_available' => 'boolean',
            'allows_half_and_half' => 'boolean',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function tax(): BelongsTo
    {
        return $this->belongsTo(Tax::class);
    }

    public function variants(): HasMany
    {
        return $this->hasMany(MenuItemVariant::class)->orderBy('sort_order');
    }

    public function modifierGroups(): BelongsToMany
    {
        return $this->belongsToMany(ModifierGroup::class, 'menu_item_modifier_group')
            ->withPivot(['id', 'min_selections', 'max_selections', 'is_required', 'is_enabled', 'sort_order'])
            ->withTimestamps()
            ->orderBy('menu_item_modifier_group.sort_order');
    }

    public function linkedInventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'linked_inventory_item_id');
    }

    public function stations(): BelongsToMany
    {
        return $this->belongsToMany(Station::class, 'station_menu_item')->withTimestamps();
    }
}
