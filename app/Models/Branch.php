<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Branch extends Model
{
    use BelongsToTenant, HasFactory;

    protected $fillable = [
        'tenant_id',
        'name',
        'code',
        'is_main',
        'address',
        'phone',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'is_main' => 'boolean',
        ];
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function assignedUsers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'branch_user')
            ->withPivot('is_default')
            ->withTimestamps();
    }

    public function employees(): BelongsToMany
    {
        return $this->belongsToMany(Employee::class, 'branch_employee')->withTimestamps();
    }

    public function customers(): BelongsToMany
    {
        return $this->belongsToMany(Customer::class, 'customer_branch')->withTimestamps();
    }

    /** Generate the next tenant-unique reference, matching inventory-pos. */
    public static function generatedCode(int $tenantId): string
    {
        $number = static::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->count() + 1;
        $candidate = 'BR-'.str_pad((string) $number, 3, '0', STR_PAD_LEFT);

        while (static::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('code', $candidate)
            ->exists()) {
            $number++;
            $candidate = 'BR-'.str_pad((string) $number, 3, '0', STR_PAD_LEFT);
        }

        return $candidate;
    }
}
