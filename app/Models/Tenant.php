<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Tenant extends Model
{
    use HasFactory, SoftDeletes;

    public const STATUS_TRIAL = 'trial';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_SUSPENDED = 'suspended';
    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'name',
        'slug',
        'status',
        'trial_ends_at',
        'suspended_at',
        'suspension_reason',
    ];

    protected function casts(): array
    {
        return [
            'trial_ends_at' => 'datetime',
            'suspended_at' => 'datetime',
        ];
    }

    public function branches(): HasMany
    {
        return $this->hasMany(Branch::class);
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function settings(): HasMany
    {
        return $this->hasMany(Setting::class);
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(SubscriptionInvoice::class);
    }

    public function tenantModules(): HasMany
    {
        return $this->hasMany(TenantModule::class);
    }

    public function currentSubscription(): ?Subscription
    {
        return $this->subscriptions()
            ->where('status', '!=', Subscription::STATUS_CANCELLED)
            ->latest('id')
            ->with('plan')
            ->first();
    }

    /** A signed-in user of this tenant may use the app. */
    public function isActive(): bool
    {
        if ($this->status === self::STATUS_ACTIVE) {
            return true;
        }

        // A trial tenant is active until the trial expires.
        return $this->status === self::STATUS_TRIAL
            && (! $this->trial_ends_at || $this->trial_ends_at->isFuture());
    }

    public function isSuspended(): bool
    {
        return $this->status === self::STATUS_SUSPENDED;
    }

    public function isExpired(): bool
    {
        return $this->status === self::STATUS_EXPIRED
            || ($this->status === self::STATUS_TRIAL && $this->trial_ends_at && $this->trial_ends_at->isPast());
    }
    public function effectiveStatus(): string
    {
        return $this->status === self::STATUS_TRIAL && $this->isExpired()
            ? self::STATUS_EXPIRED
            : $this->status;
    }

    public function scopeInEffectiveStatus(Builder $query, string $status): Builder
    {
        $lapsedTrial = fn (Builder $q) => $q->where('status', self::STATUS_TRIAL)
            ->whereNotNull('trial_ends_at')
            ->where('trial_ends_at', '<=', now());

        return match ($status) {
            self::STATUS_TRIAL => $query->where('status', self::STATUS_TRIAL)
                ->where(fn (Builder $q) => $q->whereNull('trial_ends_at')->orWhere('trial_ends_at', '>', now())),
            self::STATUS_EXPIRED => $query->where(fn (Builder $q) => $q->where('status', self::STATUS_EXPIRED)->orWhere($lapsedTrial)),
            default => $query->where('status', $status),
        };
    }
    public static function effectiveStatusCounts(): array
    {
        $count = fn (string $status) => static::withTrashed()->inEffectiveStatus($status)->count();

        return [
            'total' => static::withTrashed()->count(),
            'trial' => $count(self::STATUS_TRIAL),
            'active' => $count(self::STATUS_ACTIVE),
            'expired' => $count(self::STATUS_EXPIRED),
            'suspended' => $count(self::STATUS_SUSPENDED),
            'cancelled' => $count(self::STATUS_CANCELLED),
        ];
    }

    public function isOnTrial(): bool
    {
        return $this->status === self::STATUS_TRIAL;
    }
    public function blockedReason(): ?string
    {
        if ($this->trashed() || $this->status === self::STATUS_CANCELLED) {
            return 'cancelled';
        }
        if ($this->isSuspended()) {
            return 'suspended';
        }
        if ($this->isExpired()) {
            return 'expired';
        }

        return $this->isActive() ? null : 'expired';
    }
}