<?php

namespace App\Models;

use App\Casts\MoneyCast;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class Subscription extends Model
{
    use BelongsToTenant;

    public const STATUS_TRIALING = 'trialing';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_GRACE = 'grace';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_SUSPENDED = 'suspended';
    public const STATUS_CANCELLED = 'cancelled';

    public const CYCLE_MONTHLY = 'monthly';
    public const CYCLE_YEARLY = 'yearly';
    public const CYCLE_CUSTOM = 'custom';

    protected $fillable = [
        'tenant_id',
        'plan_id',
        'code',
        'status',
        'billing_cycle',
        'price',
        'started_at',
        'trial_ends_at',
        'current_period_start',
        'current_period_end',
        'grace_ends_at',
        'cancelled_at',
        'expired_at',
        'cancellation_reason',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'price' => MoneyCast::class,
            'started_at' => 'datetime',
            'trial_ends_at' => 'datetime',
            'current_period_start' => 'datetime',
            'current_period_end' => 'datetime',
            'grace_ends_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'expired_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $sub) {
            if (empty($sub->code)) {
                do {
                    $code = 'SUB-'.Str::upper(Str::random(8));
                } while (static::withoutGlobalScopes()->where('code', $code)->exists());
                $sub->code = $code;
            }
        });
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(SubscriptionInvoice::class);
    }

    public function tenantModules(): HasMany
    {
        return $this->hasMany(TenantModule::class);
    }

    /* ---- Windows ---------------------------------------------------------- */

    /** When the subscription runs out altogether (trial end for a trial-only one). */
    public function endsAt(): ?Carbon
    {
        return $this->current_period_end ?? $this->trial_ends_at;
    }

    public function isTrialOnly(): bool
    {
        return $this->trial_ends_at !== null
            && ($this->current_period_end === null || $this->current_period_end->equalTo($this->trial_ends_at));
    }

    /** A trial that a paid period follows straight on from. */
    public function hasPaidPeriod(): bool
    {
        return $this->current_period_end !== null && ! $this->isTrialOnly();
    }

    public function onTrial(): bool
    {
        return $this->status === self::STATUS_TRIALING && $this->trial_ends_at?->isFuture();
    }

    public function trialEnded(): bool
    {
        return $this->trial_ends_at !== null && $this->trial_ends_at->isPast();
    }

    public function hasEnded(): bool
    {
        $end = $this->endsAt();

        return $end !== null && $end->isPast();
    }

    /** Whole days until the trial ends (0 once it has). */
    public function trialDaysRemaining(): int
    {
        if (! $this->trial_ends_at || $this->trial_ends_at->isPast()) {
            return 0;
        }

        return (int) ceil(now()->floatDiffInDays($this->trial_ends_at, false));
    }

    /** Whole days until it runs out; null when open-ended. */
    public function daysRemaining(): ?int
    {
        $end = $this->endsAt();
        if (! $end) {
            return null;
        }

        return max(0, (int) ceil(now()->floatDiffInDays($end, false)));
    }

    /* ---- Status ----------------------------------------------------------- */

    /** A subscription grants access while trialing, active, or in grace. */
    public function grantsAccess(): bool
    {
        return in_array($this->status, [
            self::STATUS_TRIALING,
            self::STATUS_ACTIVE,
            self::STATUS_GRACE,
        ], true);
    }

    public function isCurrent(): bool
    {
        return ! in_array($this->status, [self::STATUS_CANCELLED], true);
    }

    /** What the status should be right now, from the dates alone. */
    public function derivedStatus(): string
    {
        if (in_array($this->status, [self::STATUS_CANCELLED, self::STATUS_SUSPENDED], true)) {
            return $this->status;
        }
        if ($this->trial_ends_at && $this->trial_ends_at->isFuture()) {
            return self::STATUS_TRIALING;
        }
        if ($this->current_period_end && $this->current_period_end->isFuture()) {
            return self::STATUS_ACTIVE;
        }
        if ($this->grace_ends_at && $this->grace_ends_at->isFuture()) {
            return self::STATUS_GRACE;
        }

        return self::STATUS_EXPIRED;
    }

    public static function cycles(): array
    {
        return [self::CYCLE_MONTHLY, self::CYCLE_YEARLY, self::CYCLE_CUSTOM];
    }
}