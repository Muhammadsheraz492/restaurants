<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class Recipe extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'recipeable_type',
        'recipeable_id',
        'notes',
    ];

    public function recipeable(): MorphTo
    {
        return $this->morphTo();
    }

    public function lines(): HasMany
    {
        return $this->hasMany(RecipeLine::class);
    }
}
