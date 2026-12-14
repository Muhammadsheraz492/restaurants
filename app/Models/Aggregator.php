<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A delivery aggregator that pushes us orders (foodpanda, Careem...). */
class Aggregator extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'name', 'code', 'api_token', 'is_active', 'auto_accept'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'auto_accept' => 'boolean'];
    }

    protected $hidden = ['api_token'];

    public function skus(): HasMany
    {
        return $this->hasMany(AggregatorSku::class);
    }
}
