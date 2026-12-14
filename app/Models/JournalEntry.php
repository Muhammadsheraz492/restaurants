<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * One side of a double-entry posting. Rows sharing a `reference` form one
 * balanced posting, so any period sums to zero across debits and credits.
 *
 * Every posting also carries an `entry_type` — the business label the journal
 * screen shows ("Sale", "Purchase", "Expense") rather than the class name that
 * produced it — and, once undone, `reversed_at` plus the `reversal_of`
 * back-pointer on the mirror posting that undid it. The journal is never
 * edited: a correction is a fresh, opposite posting.
 */
class JournalEntry extends Model
{
    use BelongsToTenant;

    /* ---- What kind of posting this is ------------------------------------ */

    public const TYPE_GENERAL = 'general';
    public const TYPE_SALES = 'sales';
    public const TYPE_PURCHASE = 'purchase';
    public const TYPE_PURCHASE_RETURN = 'purchase_return';
    public const TYPE_PAYMENT = 'payment';
    public const TYPE_RECEIPT = 'receipt';
    public const TYPE_EXPENSE = 'expense';
    public const TYPE_PAYROLL = 'payroll';
    public const TYPE_INVENTORY = 'inventory';
    public const TYPE_ADJUSTMENT = 'adjustment';
    public const TYPE_OPENING = 'opening';
    public const TYPE_CLOSING = 'closing';
    public const TYPE_INVESTMENT = 'investment';
    public const TYPE_WITHDRAWAL = 'withdrawal';
    public const TYPE_REVERSAL = 'reversal';

    /** Every type with the label the screens print, in reading order. */
    public const TYPE_LABELS = [
        self::TYPE_GENERAL => 'General',
        self::TYPE_SALES => 'Sale',
        self::TYPE_PURCHASE => 'Purchase',
        self::TYPE_PURCHASE_RETURN => 'Purchase return',
        self::TYPE_PAYMENT => 'Payment',
        self::TYPE_RECEIPT => 'Receipt',
        self::TYPE_EXPENSE => 'Expense',
        self::TYPE_PAYROLL => 'Payroll',
        self::TYPE_INVENTORY => 'Inventory',
        self::TYPE_ADJUSTMENT => 'Adjustment',
        self::TYPE_OPENING => 'Opening balance',
        self::TYPE_CLOSING => 'Closing',
        self::TYPE_INVESTMENT => 'Investment',
        self::TYPE_WITHDRAWAL => 'Withdrawal',
        self::TYPE_REVERSAL => 'Reversal',
    ];

    /**
     * The types a person may choose when hand-posting. Everything else is
     * stamped by the document that produced the posting, so it can never be
     * claimed by a manual entry.
     */
    public const MANUAL_TYPES = [self::TYPE_GENERAL, self::TYPE_ADJUSTMENT];

    /**
     * Postings the journal may reverse: hand-posted ones, plus owner capital
     * movements, which are posted straight from the Capital screen with no
     * source document to correct them from.
     */
    public const REVERSIBLE_TYPES = [...self::MANUAL_TYPES, self::TYPE_INVESTMENT, self::TYPE_WITHDRAWAL];

    /**
     * source class => the type a posting from that document carries. Used both
     * by LedgerService when a caller does not name a type and by the migration
     * that backfilled the journal.
     */
    public const SOURCE_TYPES = [
        GoodsReceipt::class => self::TYPE_PURCHASE,
        PurchaseReturn::class => self::TYPE_PURCHASE_RETURN,
        SupplierPayment::class => self::TYPE_PAYMENT,
        Supplier::class => self::TYPE_OPENING,
        OpeningBalanceEntry::class => self::TYPE_OPENING,
        PayrollRun::class => self::TYPE_PAYROLL,
        Expense::class => self::TYPE_EXPENSE,
        StockMovement::class => self::TYPE_INVENTORY,
        StockCount::class => self::TYPE_INVENTORY,
        Wastage::class => self::TYPE_INVENTORY,
        Order::class => self::TYPE_SALES,
        Invoice::class => self::TYPE_SALES,
    ];

    protected $fillable = [
        'tenant_id', 'branch_id', 'account_id', 'business_date', 'reference',
        'entry_type', 'reversal_of', 'reversed_at',
        'description', 'debit', 'credit', 'source_type', 'source_id', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'business_date' => 'date',
            'reversed_at' => 'datetime',
            'debit' => 'integer',
            'credit' => 'integer',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function source(): MorphTo
    {
        return $this->morphTo();
    }

    /** The type a posting from this source carries when none is given. */
    public static function typeForSource(?string $sourceClass): string
    {
        return self::SOURCE_TYPES[$sourceClass] ?? self::TYPE_GENERAL;
    }

    public static function label(?string $type): string
    {
        return self::TYPE_LABELS[$type] ?? self::TYPE_LABELS[self::TYPE_GENERAL];
    }

    public function isReversed(): bool
    {
        return $this->reversed_at !== null;
    }

    /** Rows belonging to one posting. */
    public function scopeReference(Builder $query, string $reference): Builder
    {
        return $query->where('reference', $reference);
    }
}
