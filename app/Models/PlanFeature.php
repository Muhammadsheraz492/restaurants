<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PlanFeature extends Model
{
    public const TYPE_LIMIT = 'limit';
    public const TYPE_FLAG = 'flag';

    protected $fillable = [
        'plan_id',
        'key',
        'type',
        'value',
    ];

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /**
     * Interpret the stored string value according to the feature type.
     * A null limit value means "unlimited".
     */
    public function typedValue(): int|bool|null
    {
        if ($this->type === self::TYPE_LIMIT) {
            return $this->value === null || $this->value === '' ? null : (int) $this->value;
        }

        return filter_var($this->value, FILTER_VALIDATE_BOOLEAN);
    }
}
