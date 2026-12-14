<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One choice inside a combo: "Choose a pizza", "Choose a drink". */
class ComboSlot extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'combo_id', 'name', 'min_choices', 'max_choices',
        'quantity', 'sort_order'];

    protected function casts(): array
    {
        return [
            'min_choices' => 'integer',
            'max_choices' => 'integer',
            'sort_order' => 'integer',
        ];
    }

    public function combo(): BelongsTo
    {
        return $this->belongsTo(Combo::class);
    }

    public function options(): HasMany
    {
        return $this->hasMany(ComboSlotOption::class)->orderBy('sort_order');
    }
}
