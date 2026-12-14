<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class PaymentMethod extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'name',
        'code',
        'opens_drawer',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'opens_drawer' => 'boolean',
            'is_active' => 'boolean',
        ];
    }
}
