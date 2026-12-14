<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * One immutable row in the stock ledger. Quantities are signed and expressed in
 * the inventory item's base unit; a positive quantity increases on-hand, a
 * negative one decreases it. Written only through StockMovementService, which
 * also moves the item's denormalised on_hand_base by the same amount.
 *
 * A movement's TYPE says why the stock moved. Some types belong to a document
 * (a delivery, a return, a sale, a stock count) and can only be written by it;
 * the rest are recorded by hand on the Stock Movements screen. Stock that
 * leaves without being sold is a real cost, so most manual types also post to
 * the ledger — see ACCOUNT_CODES and LedgerService::postStockMovement().
 */
class StockMovement extends Model
{
    use BelongsToTenant;

    /* ---- Document-written types ------------------------------------------ */

    public const TYPE_PURCHASE = 'purchase';
    public const TYPE_SALE = 'sale';
    /** Stock going back to the supplier — the mirror of a purchase. */
    public const TYPE_PURCHASE_RETURN = 'purchase_return';
    public const TYPE_COUNT_CORRECTION = 'count_correction';
    public const TYPE_SALE_REVERSAL = 'sale_reversal';

    /* ---- Hand-recorded types --------------------------------------------- */

    public const TYPE_WASTAGE = 'wastage';
    public const TYPE_DAMAGE = 'damage';
    public const TYPE_EXPIRED = 'expired';
    public const TYPE_STAFF_MEAL = 'staff_meal';
    public const TYPE_COMPLIMENTARY = 'complimentary';
    public const TYPE_TRANSFER = 'transfer';
    public const TYPE_ADJUSTMENT = 'adjustment';
    public const TYPE_OPENING = 'opening';

    /** Every type with the label the screens print. */
    public const TYPE_LABELS = [
        self::TYPE_PURCHASE => 'Purchase',
        self::TYPE_PURCHASE_RETURN => 'Purchase return',
        self::TYPE_SALE => 'Sale',
        self::TYPE_SALE_REVERSAL => 'Sale reversal',
        self::TYPE_COUNT_CORRECTION => 'Count correction',
        self::TYPE_WASTAGE => 'Wastage',
        self::TYPE_DAMAGE => 'Damage',
        self::TYPE_EXPIRED => 'Expired',
        self::TYPE_STAFF_MEAL => 'Staff meal',
        self::TYPE_COMPLIMENTARY => 'Complimentary',
        self::TYPE_TRANSFER => 'Transfer',
        self::TYPE_ADJUSTMENT => 'Adjustment',
        self::TYPE_OPENING => 'Opening stock',
    ];

    /**
     * Which way each hand-recorded type moves stock: 'out' always reduces,
     * 'in' always increases, 'either' takes the sign the user gives it.
     *
     * The screen uses this to fix the sign for the user — nobody should have to
     * remember that wastage is typed as a negative number.
     */
    public const DIRECTIONS = [
        self::TYPE_WASTAGE => 'out',
        self::TYPE_DAMAGE => 'out',
        self::TYPE_EXPIRED => 'out',
        self::TYPE_STAFF_MEAL => 'out',
        self::TYPE_COMPLIMENTARY => 'out',
        self::TYPE_OPENING => 'in',
        // Transfer is deliberately absent: with one on-hand figure per item there
        // is no destination branch for it to reach, so it could only ever make
        // stock vanish without a posting. It stays in TYPE_LABELS for old rows.
        self::TYPE_ADJUSTMENT => 'either',
    ];

    /**
     * The account the OTHER side of a movement lands on — Inventory is always
     * one side, and this is what faces it.
     *
     * A type absent from this map posts nothing: purchases, returns and sales
     * are already posted by the documents that produced them.
     * An `either` type carries two entries, one per direction.
     */
    public const ACCOUNT_CODES = [
        self::TYPE_WASTAGE => ['out' => '5600'],
        self::TYPE_DAMAGE => ['out' => '5600'],
        self::TYPE_EXPIRED => ['out' => '5600'],
        self::TYPE_STAFF_MEAL => ['out' => '5700'],
        self::TYPE_COMPLIMENTARY => ['out' => '5800'],
        // A correction is a loss or a windfall, never cost of sales.
        self::TYPE_ADJUSTMENT => ['out' => '5500', 'in' => '4700'],
        // Stock the business already had when the books opened.
        self::TYPE_OPENING => ['in' => '3500'],
    ];

    protected $fillable = [
        'tenant_id',
        'branch_id',
        'inventory_item_id',
        // The batch this movement drew on; null when it spanned several.
        'stock_id',
        'type',
        'quantity_base',
        'unit_cost',
        'value',
        'source_type',
        'source_id',
        'reason_code',
        'reason',
        'business_date',
        'journal_reference',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'quantity_base' => 'decimal:8',
            'unit_cost' => 'decimal:4',
            'value' => 'integer',
            'business_date' => 'date',
        ];
    }

    /** @return list<string> */
    public static function types(): array
    {
        return array_keys(self::TYPE_LABELS);
    }

    /** The types a person may record by hand, in the order the screen lists them. */
    public static function manualTypes(): array
    {
        return array_keys(self::DIRECTIONS);
    }

    public static function label(?string $type): string
    {
        return self::TYPE_LABELS[$type] ?? (string) $type;
    }

    /** 'in', 'out' or 'either' — how a hand-recorded type moves stock. */
    public static function directionFor(string $type): string
    {
        return self::DIRECTIONS[$type] ?? 'either';
    }

    /** Which way this row actually went, from the sign it was written with. */
    public function direction(): string
    {
        return (float) $this->quantity_base < 0 ? 'out' : 'in';
    }

    /**
     * Where a legacy wastage document's reason lands.
     *
     * The wastage screen recorded everything as one `wastage` type and put the
     * real reason in reason_code, so a staff meal booked through it has to
     * reach Staff Meals rather than Spoilage. New movements name the reason in
     * the type itself and never reach this map.
     */
    public const REASON_ACCOUNT_CODES = [
        'spoilage' => '5600',
        'breakage' => '5600',
        'expiry' => '5600',
        'staff_meal' => '5700',
        'complaint' => '5800',
        'training' => '5800',
    ];

    /** The account facing Inventory for this row, or null when it posts nothing. */
    public function accountCode(): ?string
    {
        $byType = self::ACCOUNT_CODES[$this->type][$this->direction()] ?? null;

        if ($byType === null) {
            return null;
        }

        // A reason only ever refines where stock LEAVING the building is
        // charged; nothing coming in is booked by reason code.
        if ($this->direction() === 'out' && $this->reason_code) {
            return self::REASON_ACCOUNT_CODES[$this->reason_code] ?? $byType;
        }

        return $byType;
    }

    /** Whether this row's type is one the ledger records a cost for. */
    public function posts(): bool
    {
        return $this->accountCode() !== null;
    }

    public function inventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class);
    }

    /** The batch this row moved, when it was a single one. */
    public function stock(): BelongsTo
    {
        return $this->belongsTo(Stock::class);
    }

    public function source(): MorphTo
    {
        return $this->morphTo();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}