<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** How an expense is classified on the P&L. */
class ExpenseCategory extends Model
{
    use BelongsToTenant;

    public const BUCKETS = ['operating', 'payroll', 'rent', 'utilities', 'other'];

    /** Next free server-generated code for this tenant, EXPC-00001 style. */
    public static function nextCode(): string
    {
        $max = 0;
        $tenantId = app(TenantContext::class)->id();
        $query = static::withoutGlobalScopes()->where('tenant_id', $tenantId);

        foreach ((clone $query)->whereNotNull('code')->pluck('code') as $code) {
            if (preg_match('/(\d+)\s*$/', (string) $code, $m)) {
                $max = max($max, (int) $m[1]);
            }
        }

        do {
            $candidate = 'EXPC-'.str_pad((string) (++$max), 5, '0', STR_PAD_LEFT);
        } while ((clone $query)->where('code', $candidate)->exists());

        return $candidate;
    }

    protected $fillable = ['tenant_id', 'branch_id', 'name', 'code', 'bucket', 'account_id', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }

    /**
     * Which chart-of-accounts line expenses here are debited to. Null falls
     * back to the bucket's default — see LedgerService::expenseAccountCode().
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
