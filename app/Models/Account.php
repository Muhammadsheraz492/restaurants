<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A chart-of-accounts line.
 *
 * The tree is two levels deep in practice: `is_header` rows (1000 Assets,
 * 1100 Current Assets) group, and leaf rows are what postings land on. Nothing
 * is ever posted to a header — its balance is the sum of its children.
 *
 * `subtype` is how the posting code finds an account without hard-coding a
 * number: LedgerService asks for "the accounts_payable account" and a tenant
 * that renumbered its books still resolves. `code` is the fallback.
 */
class Account extends Model
{
    use BelongsToTenant;

    public const TYPE_ASSET = 'asset';
    public const TYPE_LIABILITY = 'liability';
    public const TYPE_EQUITY = 'equity';
    public const TYPE_INCOME = 'income';
    public const TYPE_EXPENSE = 'expense';

    public const BALANCE_DEBIT = 'debit';
    public const BALANCE_CREDIT = 'credit';

    protected $fillable = [
        'tenant_id', 'parent_id', 'code', 'name', 'description', 'type', 'subtype',
        'normal_balance', 'level', 'is_header', 'is_system', 'is_cash',
        'is_bank_account', 'bank_name', 'bank_account_number', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'level' => 'integer',
            'is_header' => 'boolean',
            'is_system' => 'boolean',
            'is_cash' => 'boolean',
            'is_bank_account' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /** @return list<string> */
    public static function types(): array
    {
        return [self::TYPE_ASSET, self::TYPE_LIABILITY, self::TYPE_EQUITY, self::TYPE_INCOME, self::TYPE_EXPENSE];
    }

    /**
     * Which side increases an account of this type, absent a contra override.
     * Assets and expenses grow on the debit side; everything else on credit.
     */
    public static function defaultNormalBalance(string $type): string
    {
        return in_array($type, [self::TYPE_ASSET, self::TYPE_EXPENSE], true)
            ? self::BALANCE_DEBIT
            : self::BALANCE_CREDIT;
    }

    /**
     * Signed balance in the account's own direction: positive means "this
     * account has moved the way it is supposed to". Without this a payable of
     * 10,000 reads as -10,000 everywhere.
     */
    public function signedBalance(int $debit, int $credit): int
    {
        return $this->normal_balance === self::BALANCE_CREDIT
            ? $credit - $debit
            : $debit - $credit;
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('code');
    }

    public function entries(): HasMany
    {
        return $this->hasMany(JournalEntry::class);
    }

    /** Leaf accounts only — the ones a journal entry may actually name. */
    public function scopePostable($query)
    {
        return $query->where('is_header', false)->where('is_active', true);
    }
}
