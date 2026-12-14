<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * A tenant's fiscal registration. Credentials are encrypted at rest, and
 * `is_enabled` decides whether sales are submitted at all — an unregistered
 * restaurant trades normally with the receipt's fiscal block left empty.
 */
class FiscalProfile extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'branch_id', 'provider', 'is_enabled',
        'environment', 'pos_id', 'credentials', 'endpoint',
    ];

    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
            // Never store an authority's credentials in the clear.
            'credentials' => 'encrypted:array',
        ];
    }

    protected $hidden = ['credentials'];

    public function isLive(): bool
    {
        return $this->is_enabled && $this->environment === 'production';
    }
}
