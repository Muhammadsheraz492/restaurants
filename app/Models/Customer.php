<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\BranchScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A customer, keyed by phone (req Phase 9), who may also hold an ACCOUNT.
 *
 * orders_count / total_spend are denormalised at checkout so the till and the
 * repeat-customer report never aggregate orders on the fly.
 *
 * `current_balance` is a second denormalisation, in paisa, and a different kind
 * of number: positive means the customer owes the restaurant, negative means
 * the restaurant is holding their money. Only CustomerLedgerService writes it,
 * and it can always be rebuilt from `customer_transactions`, which is the
 * source of truth.
 */
class Customer extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'branch_id', 'code', 'phone', 'name', 'email', 'notes', 'is_active',
        'customer_group', 'tax_number', 'payment_terms_days', 'credit_limit',
        'opening_balance', 'opening_balance_date', 'opening_balance_posted_at', 'current_balance',
        'orders_count', 'total_spend', 'first_order_at', 'last_order_at',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'orders_count' => 'integer',
            'total_spend' => 'integer',
            'payment_terms_days' => 'integer',
            'credit_limit' => 'integer',
            'opening_balance' => 'integer',
            'current_balance' => 'integer',
            'opening_balance_date' => 'date',
            'opening_balance_posted_at' => 'datetime',
            'first_order_at' => 'datetime',
            'last_order_at' => 'datetime',
        ];
    }

    /** Next free code for this tenant, CUS-00001 style. */
    public static function nextCode(): string
    {
        // Scan every code for its numeric suffix rather than reading the newest
        // row's code: a custom code with no digits ("VIP", or a supplier-style
        // prefix) on the newest row used to reset the sequence to CUS-00001,
        // which then collided with the existing code and failed the unique
        // validation on a field the user never even filled in.
        $max = 0;

        foreach (static::withoutGlobalScopes()->whereNotNull('code')->pluck('code') as $code) {
            if (preg_match('/(\d+)\s*$/', (string) $code, $m)) {
                $max = max($max, (int) $m[1]);
            }
        }

        // Walk forward until the code is genuinely free, so a gap or a
        // hand-typed code can never hand back a duplicate.
        do {
            $candidate = 'CUS-'.str_pad((string) (++$max), 5, '0', STR_PAD_LEFT);
        } while (static::withoutGlobalScopes()->where('code', $candidate)->exists());

        return $candidate;
    }

    /** A customer who has ordered more than once. */
    public function isRepeat(): bool
    {
        return (int) $this->orders_count > 1;
    }

    /**
     * May this customer put anything at all on a tab?
     *
     * A null limit means unlimited — the owner's own account. Zero, the
     * default, means cash only, which is the right answer for a walk-in.
     */
    public function allowsCredit(): bool
    {
        return $this->credit_limit === null || (int) $this->credit_limit > 0;
    }

    /**
     * Over the agreed credit ceiling. A null limit means "no ceiling", so it
     * can never be exceeded.
     */
    public function hasExceededCreditLimit(?int $branchId = null): bool
    {
        return $this->credit_limit !== null && $this->balanceForBranch($branchId) > (int) $this->credit_limit;
    }

    /** Headroom left on the tab, in paisa. Null when the limit is unlimited. */
    public function availableCredit(?int $branchId = null): ?int
    {
        if ($this->credit_limit === null) {
            return null;
        }

        return max(0, (int) $this->credit_limit - $this->balanceForBranch($branchId));
    }

    /**
     * The day this customer's tab falls due, counted from the last event that
     * put money on it. Null when they owe nothing or the terms are immediate.
     */
    public function dueDate(?int $branchId = null): ?string
    {
        if ($this->balanceForBranch($branchId) <= 0 || (int) $this->payment_terms_days <= 0) {
            return null;
        }

        $contextBranchIds = $branchId !== null
            ? collect([(int) $branchId])
            : auth()->user()?->branchIdsForCurrentContext();

        $last = $this->transactions()->withoutGlobalScope(BranchScope::class)
            ->when($contextBranchIds !== null, fn ($q) => $q->where(function ($branchQuery) use ($contextBranchIds) {
                $branchQuery->whereIn('branch_id', $contextBranchIds->all())->orWhereNull('branch_id');
            }))
            ->where('type', CustomerTransaction::TYPE_DEBIT)
            ->orderByDesc('transaction_date')
            ->value('transaction_date');

        return $last
            ? \Illuminate\Support\Carbon::parse($last)->addDays((int) $this->payment_terms_days)->toDateString()
            : null;
    }

    public function addresses(): HasMany
    {
        return $this->hasMany(CustomerAddress::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function branches(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'customer_branch')->withTimestamps();
    }

    public function scopeForBranch(Builder $query, int $branchId): Builder
    {
        $table = $query->getModel()->getTable();

        return $query->where(function (Builder $branchQuery) use ($branchId, $table): void {
            $branchQuery
                ->where("{$table}.branch_id", $branchId)
                ->orWhereHas('branches', fn (Builder $branches) => $branches->whereKey($branchId))
                ->orWhereNull("{$table}.branch_id");
        });
    }

    public function syncBranchMemberships(array $branchIds, int|string|null $primaryId = null): void
    {
        $ids = collect($branchIds)
            ->filter(fn ($id) => $id !== null && $id !== '')
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->values();

        $primary = $ids->contains((int) $primaryId)
            ? (int) $primaryId
            : $ids->first();

        $this->branches()->sync($ids->all());
        $this->forceFill(['branch_id' => $primary ?: null])->save();
    }

    /** Balance for one branch; null keeps the compatibility all-branch total. */
    public function balanceForBranch(?int $branchId = null): int
    {
        $query = $this->transactions()->withoutGlobalScope(BranchScope::class);
        $contextBranchIds = $branchId !== null
            ? collect([(int) $branchId])
            : auth()->user()?->branchIdsForCurrentContext();

        if ($contextBranchIds !== null) {
            $query->where(function (Builder $branchQuery) use ($contextBranchIds): void {
                $branchQuery->whereIn('branch_id', $contextBranchIds->all())->orWhereNull('branch_id');
            });
        }

        return (int) $query
            ->selectRaw("COALESCE(SUM(CASE WHEN type = 'debit' THEN amount ELSE -amount END), 0) AS balance")
            ->value('balance');
    }

    public function loyaltyAccount(): HasOne
    {
        return $this->hasOne(LoyaltyAccount::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(CustomerPayment::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(CustomerTransaction::class);
    }

    /** Anything at all on the account — blocks a hard delete. */
    public function hasHistory(): bool
    {
        return $this->orders()->withoutGlobalScope(BranchScope::class)->exists()
            || $this->payments()->withoutGlobalScope(BranchScope::class)->exists()
            || $this->transactions()->withoutGlobalScope(BranchScope::class)->exists();
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /** Free-text match across the fields someone would actually type. */
    public function scopeSearch($query, ?string $term)
    {
        if (! filled($term)) {
            return $query;
        }

        return $query->where(fn ($q) => $q
            ->where('name', 'like', "%{$term}%")
            ->orWhere('code', 'like', "%{$term}%")
            ->orWhere('phone', 'like', "%{$term}%")
            ->orWhere('email', 'like', "%{$term}%")
            ->orWhere('tax_number', 'like', "%{$term}%"));
    }
}
