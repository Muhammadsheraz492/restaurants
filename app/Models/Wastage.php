<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * A write-off document. Posting it writes one negative `wastage` movement per
 * line, each carrying the line's reason code so wastage-by-reason reports read
 * straight off the stock ledger.
 */
class Wastage extends Model
{
    use BelongsToTenant;

    public const REASON_SPOILAGE = 'spoilage';
    public const REASON_BREAKAGE = 'breakage';
    public const REASON_STAFF_MEAL = 'staff_meal';
    public const REASON_COMPLAINT = 'complaint';
    public const REASON_TRAINING = 'training';
    public const REASON_EXPIRY = 'expiry';

    /**
     * What each reason is called on screen. Wastage is recorded as a stock
     * movement now, but rows written by the old wastage screen still carry
     * these codes and the reports still have to name them.
     */
    public const REASON_LABELS = [
        self::REASON_SPOILAGE => 'Spoilage',
        self::REASON_BREAKAGE => 'Breakage',
        self::REASON_STAFF_MEAL => 'Staff meal',
        self::REASON_COMPLAINT => 'Complaint',
        self::REASON_TRAINING => 'Training',
        self::REASON_EXPIRY => 'Expiry',
    ];

    protected $fillable = [
        'tenant_id', 'branch_id', 'number', 'business_date',
        'notes', 'total_value', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'business_date' => 'date',
            'total_value' => 'integer',
        ];
    }

    /** @return list<string> */
    public static function reasonCodes(): array
    {
        return [
            self::REASON_SPOILAGE,
            self::REASON_BREAKAGE,
            self::REASON_STAFF_MEAL,
            self::REASON_COMPLAINT,
            self::REASON_TRAINING,
            self::REASON_EXPIRY,
        ];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(WastageLine::class);
    }

    public function movements(): MorphMany
    {
        return $this->morphMany(StockMovement::class, 'source');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
