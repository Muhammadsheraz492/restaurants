<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Tax extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'name',
        'rate',
        'is_inclusive',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'rate' => 'decimal:4',
            'is_inclusive' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function menuItems(): HasMany
    {
        return $this->hasMany(MenuItem::class);
    }

    public function combos(): HasMany
    {
        return $this->hasMany(Combo::class);
    }

    /** Everything charging this tax. Non-zero means it cannot be deleted. */
    public function usageCount(): int
    {
        return $this->menuItems()->count() + $this->combos()->count();
    }

    /** "16% on top", or "16% included" when the price already contains it. */
    public function rateLabel(): string
    {
        $rate = rtrim(rtrim(number_format((float) $this->rate, 4, '.', ''), '0'), '.');

        return $rate.'% '.($this->is_inclusive ? 'included' : 'on top');
    }
}
