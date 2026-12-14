<?php

namespace App\Models;

use App\Casts\MoneyCast;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Plan extends Model
{
    public const CYCLE_MONTHLY = 'monthly';
    public const CYCLE_YEARLY = 'yearly';
    public const CYCLE_CUSTOM = 'custom';

    protected $fillable = [
        'name',
        'slug',
        'description',
        'price',
        'price_yearly',
        'billing_period',
        'trial_days',
        'has_trial',
        'is_active',
        'is_public',
        'is_popular',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'price' => MoneyCast::class,
            'price_yearly' => MoneyCast::class,
            'has_trial' => 'boolean',
            'is_active' => 'boolean',
            'is_public' => 'boolean',
            'is_popular' => 'boolean',
            'trial_days' => 'integer',
            'sort_order' => 'integer',
        ];
    }

    public function features(): HasMany
    {
        return $this->hasMany(PlanFeature::class);
    }

    /** The modules this plan includes (core modules are implied on top). */
    public function modules(): BelongsToMany
    {
        return $this->belongsToMany(Module::class, 'plan_module')->withTimestamps();
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    /** What one period costs on this plan, for the cycle asked. */
    public function priceFor(string $cycle): Money
    {
        return $cycle === self::CYCLE_YEARLY ? $this->price_yearly : $this->price;
    }

    /**
     * Every module slug a tenant on this plan gets: the plan's own plus the
     * core ones, which are never optional.
     *
     * @return array<int, string>
     */
    public function moduleSlugs(): array
    {
        $own = $this->modules->pluck('slug');
        $core = Module::where('is_core', true)->pluck('slug');

        return $own->merge($core)->unique()->values()->all();
    }

    /**
     * The plan's limits as a flat key => int|null map (null = unlimited).
     *
     * @return array<string, int|bool|null>
     */
    public function featureMap(): array
    {
        return $this->features
            ->mapWithKeys(fn (PlanFeature $f) => [$f->key => $f->typedValue()])
            ->all();
    }

    public function scopeActive($q)
    {
        return $q->where('is_active', true);
    }

    public function scopeOrdered($q)
    {
        return $q->orderBy('sort_order')->orderBy('id');
    }
}
