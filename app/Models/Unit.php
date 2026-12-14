<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Unit extends Model
{
    use BelongsToTenant;

    public const DIMENSION_WEIGHT = 'weight';
    public const DIMENSION_VOLUME = 'volume';
    public const DIMENSION_COUNT = 'count';

    public const DIMENSIONS = [
        self::DIMENSION_WEIGHT => 'Weight',
        self::DIMENSION_VOLUME => 'Volume',
        self::DIMENSION_COUNT => 'Count',
    ];

    protected $fillable = [
        'tenant_id',
        'name',
        'code',
        'dimension',
        'base_unit_id',
        'conversion_factor',
        'is_base',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'conversion_factor' => 'decimal:6',
            'is_base' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /** The base this unit is defined against; null when it IS a base. */
    public function baseUnit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'base_unit_id');
    }

    /** The units created from this one. Only a base unit has any. */
    public function derivedUnits(): HasMany
    {
        return $this->hasMany(Unit::class, 'base_unit_id');
    }

    public function inventoryItems(): HasMany
    {
        return $this->hasMany(InventoryItem::class, 'base_unit_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeBase(Builder $query): Builder
    {
        return $query->where('is_base', true);
    }

    public function isBase(): bool
    {
        return (bool) $this->is_base;
    }

    /** The base this unit measures in — itself, when it is one. */
    public function baseId(): int
    {
        return $this->is_base ? (int) $this->id : (int) $this->base_unit_id;
    }

    /** How many base units one of this unit is worth. */
    public function factor(): float
    {
        return $this->is_base ? 1.0 : (float) $this->conversion_factor;
    }

    public function toBase(float $quantity): float
    {
        return $quantity * $this->factor();
    }

    public function fromBase(float $quantity): float
    {
        $factor = $this->factor();

        return $factor == 0.0 ? 0.0 : $quantity / $factor;
    }

    public function dimensionLabel(): string
    {
        return self::DIMENSIONS[$this->dimension] ?? (string) $this->dimension;
    }

    /** "1 kg = 1000 g", or just the code for a base unit. */
    public function conversionLabel(): string
    {
        if ($this->is_base) {
            return "Base unit ({$this->code})";
        }

        $base = $this->baseUnit?->code ?? '?';

        return "1 {$this->code} = ".rtrim(rtrim(number_format($this->factor(), 6, '.', ''), '0'), '.')." {$base}";
    }
}