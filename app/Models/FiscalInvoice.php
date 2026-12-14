<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One attempt to fiscalise an invoice. Written `pending` at checkout and
 * completed by a queued job, so the sale itself never waits on the authority.
 */
class FiscalInvoice extends Model
{
    use BelongsToTenant;

    public const STATUS_PENDING = 'pending';
    public const STATUS_SUBMITTED = 'submitted';
    public const STATUS_FAILED = 'failed';
    public const STATUS_SKIPPED = 'skipped';

    protected $fillable = [
        'tenant_id', 'branch_id', 'invoice_id', 'order_id', 'status', 'business_date',
        'fiscal_number', 'fiscal_qr', 'provider', 'attempts', 'submitted_at',
        'last_error', 'request_payload', 'response_payload',
    ];

    protected function casts(): array
    {
        return [
            'business_date' => 'date',
            'attempts' => 'integer',
            'submitted_at' => 'datetime',
            'request_payload' => 'array',
            'response_payload' => 'array',
        ];
    }

    /** @return list<string> */
    public static function statuses(): array
    {
        return [self::STATUS_PENDING, self::STATUS_SUBMITTED, self::STATUS_FAILED, self::STATUS_SKIPPED];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
