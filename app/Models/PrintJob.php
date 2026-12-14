<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PrintJob extends Model
{
    use BelongsToTenant;

    public const TYPE_RECEIPT = 'receipt';
    public const TYPE_KITCHEN = 'kitchen';
    public const TYPE_REPORT = 'report';
    public const TYPE_DRAWER = 'drawer';

    public const STATUS_QUEUED = 'queued';
    public const STATUS_PRINTING = 'printing';
    public const STATUS_DONE = 'done';
    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'tenant_id',
        'branch_id',
        'order_id',
        'invoice_id',
        'type',
        'printer_target',
        'copies',
        'open_drawer',
        'payload',
        'status',
        'attempts',
        'max_attempts',
        'last_error',
        'printed_at',
    ];

    protected function casts(): array
    {
        return [
            'open_drawer' => 'boolean',
            'printed_at' => 'datetime',
            'payload' => 'array',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
