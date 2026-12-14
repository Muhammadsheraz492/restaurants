<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A customer's points wallet. points_balance is the running total of the
 * transaction ledger; LoyaltyService is its only writer.
 */
class LoyaltyAccount extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'customer_id', 'points_balance', 'lifetime_points'];

    protected function casts(): array
    {
        return ['points_balance' => 'integer', 'lifetime_points' => 'integer'];
    }

    /** What the balance is worth right now, in paisa. */
    public function valueInPaisa(): int
    {
        return (int) $this->points_balance * (int) config('loyalty.point_value_paisa', 100);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(LoyaltyTransaction::class);
    }
}
