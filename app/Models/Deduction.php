<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Anything withheld from pay. A recurring deduction applies to every run until
 * it is switched off; a one-off applies to the run covering its date.
 */
class Deduction extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'employee_id', 'type', 'description',
        'amount', 'effective_on', 'is_recurring', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'effective_on' => 'date',
            'is_recurring' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
