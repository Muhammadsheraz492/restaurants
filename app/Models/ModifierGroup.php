<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ModifierGroup extends Model
{
    use BelongsToTenant;

    public const SELECTION_SINGLE = 'single';
    public const SELECTION_MULTIPLE = 'multiple';

    protected $fillable = [
        'tenant_id',
        'name',
        'selection_type',
        'applies_to_all',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'applies_to_all' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function modifiers(): HasMany
    {
        return $this->hasMany(Modifier::class)->orderBy('sort_order');
    }

    /**
     * The products this group is attached to. Ignored while `applies_to_all`
     * is set — the group then reaches every product without a pivot row.
     */
    public function menuItems(): BelongsToMany
    {
        return $this->belongsToMany(MenuItem::class, 'menu_item_modifier_group')
            ->withPivot(['id', 'min_selections', 'max_selections', 'is_required', 'is_enabled', 'sort_order'])
            ->withTimestamps();
    }
}
