<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A part of the system a plan can include: the kitchen display, delivery,
 * accounting… Core modules come with every plan and cannot be switched off.
 */
class Module extends Model
{
    protected $fillable = ['slug', 'name', 'description', 'is_core', 'icon', 'sort_order', 'is_active'];

    protected function casts(): array
    {
        return [
            'is_core' => 'boolean',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function plans(): BelongsToMany
    {
        return $this->belongsToMany(Plan::class, 'plan_module')->withTimestamps();
    }

    public function scopeActive($q)
    {
        return $q->where('is_active', true);
    }

    public function scopeOrdered($q)
    {
        return $q->orderBy('sort_order')->orderBy('name');
    }
}
