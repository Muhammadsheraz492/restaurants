<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One account's amount inside an opening-balance entry. The amount sits on
 * the account's normal side — debit for an asset, credit for a liability or
 * equity row — so the two sides of the entry balance by construction.
 */
class OpeningBalanceLine extends Model
{
    use BelongsToTenant;

    protected $fillable = ['opening_balance_entry_id', 'account_id', 'debit', 'credit'];

    protected function casts(): array
    {
        return ['debit' => 'integer', 'credit' => 'integer'];
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(OpeningBalanceEntry::class, 'opening_balance_entry_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
