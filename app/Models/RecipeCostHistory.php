<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RecipeCostHistory extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'recipe_id',
        'cost',
        'selling_price',
        'changed_at',
    ];

    protected function casts(): array
    {
        return [
            'cost' => 'integer',
            'selling_price' => 'integer',
            'changed_at' => 'datetime',
        ];
    }

    public function recipe(): BelongsTo
    {
        return $this->belongsTo(Recipe::class);
    }
}
