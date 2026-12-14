<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Who we buy from, and what we owe them.
 *
 * `current_balance` is a denormalised running total in paisa — positive means
 * we owe the supplier. It is maintained by SupplierLedgerService and can always
 * be rebuilt from `supplier_transactions`, which is the source of truth.
 */
class Supplier extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'name', 'code',
        // Contact
        'contact_name', 'phone', 'mobile', 'email', 'website',
        'address', 'city', 'state', 'postal_code', 'country',
        // Terms
        'tax_number', 'payment_terms_days', 'credit_limit',
        // Balances
        'opening_balance', 'opening_balance_date', 'opening_balance_posted_at', 'current_balance',
        // Bank
        'bank_name', 'bank_branch', 'bank_account_title', 'bank_account_number', 'bank_iban',
        'notes', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'payment_terms_days' => 'integer',
            'credit_limit' => 'integer',
            'opening_balance' => 'integer',
            'current_balance' => 'integer',
            'opening_balance_date' => 'date',
            'opening_balance_posted_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    /** Next free code for this tenant, SUP-00001 style. */
    public static function nextCode(): string
    {
        $last = static::query()->whereNotNull('code')->orderByDesc('id')->value('code');

        $seq = ($last && preg_match('/(\d+)\s*$/', (string) $last, $m)) ? (int) $m[1] : 0;

        return 'SUP-'.str_pad((string) ($seq + 1), 5, '0', STR_PAD_LEFT);
    }

    /** Address as one line, for the statement header and print-outs. */
    public function fullAddress(): string
    {
        return implode(', ', array_filter([
            $this->address, $this->city, $this->state, $this->postal_code, $this->country,
        ]));
    }

    /**
     * Over the agreed credit ceiling. A null or zero limit means "no ceiling",
     * which is the default — the UI warns on this, it never blocks a delivery.
     */
    public function hasExceededCreditLimit(): bool
    {
        return (int) $this->credit_limit > 0 && (int) $this->current_balance > (int) $this->credit_limit;
    }

    /** Headroom left against the credit limit, in paisa. Null when unlimited. */
    public function availableCredit(): ?int
    {
        if ((int) $this->credit_limit <= 0) {
            return null;
        }

        return max(0, (int) $this->credit_limit - (int) $this->current_balance);
    }

    public function purchaseReturns(): HasMany
    {
        return $this->hasMany(PurchaseReturn::class);
    }

    public function purchaseOrders(): HasMany
    {
        return $this->hasMany(PurchaseOrder::class);
    }

    public function goodsReceipts(): HasMany
    {
        return $this->hasMany(GoodsReceipt::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(SupplierPayment::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(SupplierTransaction::class);
    }

    /** Anything at all bought from them — blocks a hard delete. */
    public function hasHistory(): bool
    {
        return $this->purchaseOrders()->exists()
            || $this->goodsReceipts()->exists()
            || $this->payments()->exists()
            || $this->transactions()->exists();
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
            ->orWhere('contact_name', 'like', "%{$term}%")
            ->orWhere('phone', 'like', "%{$term}%")
            ->orWhere('mobile', 'like', "%{$term}%")
            ->orWhere('email', 'like', "%{$term}%")
            ->orWhere('tax_number', 'like', "%{$term}%"));
    }
}
