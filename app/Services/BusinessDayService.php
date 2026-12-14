<?php

namespace App\Services;

use App\Models\Setting;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Resolves the "business date" for a moment in time. A restaurant's trading
 * day often starts at, say, 06:00, so a sale rung at 01:00 belongs to the
 * previous calendar day. The day-start time is configurable per tenant/branch
 * via settings (key: day_start_time, "HH:MM"), defaulting to midnight.
 *
 * Phase 8 will layer date-range overrides (e.g. Ramadan) on top of this.
 */
class BusinessDayService
{
    public const DEFAULT_DAY_START = '00:00';
    public const SETTING_KEY = 'day_start_time';
    public const TIMEZONE_SETTING_KEY = 'timezone';
    /**
     * The timezone a restaurant keeps its dates in unless it has chosen its
     * own: APP_BUSINESS_TIMEZONE, set once per server (Pakistan by default).
     */
    public static function defaultTimezone(): string
    {
        return (string) config('app.business_timezone', 'Asia/Karachi');
    }

    /** @return array<string, string> */
    public static function timezoneOptions(): array
    {
        return [
            'Asia/Karachi' => 'Pakistan (UTC+05:00)',
            'Asia/Dubai' => 'United Arab Emirates (UTC+04:00)',
            'Asia/Kolkata' => 'India (UTC+05:30)',
            'Asia/Dhaka' => 'Bangladesh (UTC+06:00)',
            'Europe/London' => 'United Kingdom',
            'Europe/Berlin' => 'Central Europe',
            'America/New_York' => 'Eastern US/Canada',
            'America/Los_Angeles' => 'Pacific US/Canada',
            'UTC' => 'UTC',
        ];
    }

    /**
     * The business date for the given moment (defaults to now), as a Y-m-d
     * date at midnight.
     */
    public function businessDate(?CarbonInterface $at = null, ?string $dayStartTime = null): CarbonImmutable
    {
        $at = $at ? CarbonImmutable::instance($at) : CarbonImmutable::now();
        $dayStartTime ??= self::DEFAULT_DAY_START;

        [$h, $m] = $this->parseTime($dayStartTime);
        $startOfToday = $at->setTime($h, $m, 0);

        // Before the day-start boundary => still the previous business day.
        return $at->lessThan($startOfToday)
            ? $startOfToday->subDay()->startOfDay()
            : $startOfToday->startOfDay();
    }

    /**
     * Resolve the business date using a tenant/branch's configured day start.
     */
    public function businessDateFor(int $tenantId, ?int $branchId = null, ?CarbonInterface $at = null): CarbonImmutable
    {
        $timezone = $this->timezoneFor($tenantId, $branchId);
        $moment = $at
            ? CarbonImmutable::instance($at)->setTimezone($timezone)
            : CarbonImmutable::now($timezone);

        return $this->businessDate($moment, $this->dayStartTimeFor($tenantId, $branchId));
    }

    /**
     * Today's calendar date in the restaurant's own timezone (Pakistan by
     * default). The app stores times in UTC, so `now()->toDateString()` still
     * says yesterday between midnight and 05:00 PKT; anything that stamps or
     * defaults a DATE asks here instead.
     */
    public static function today(): string
    {
        $tenantId = app(TenantContext::class)->id();
        $timezone = $tenantId ? app(self::class)->timezoneFor($tenantId) : self::defaultTimezone();

        return CarbonImmutable::now($timezone)->toDateString();
    }

    /** Resolve the tenant-wide timezone used for every branch's dates/displays. */
    public function timezoneFor(int $tenantId, ?int $branchId = null): string
    {
        $value = $this->settingValueFor($tenantId, null, self::TIMEZONE_SETTING_KEY);
        if (is_array($value)) {
            $value = $value['value'] ?? reset($value) ?: null;
        }

        return is_string($value) && $this->isValidTimezone($value)
            ? $value
            : self::defaultTimezone();
    }

    /** Store a validated tenant-wide timezone and return the normalized value. */
    public function saveTimezone(int $tenantId, string $timezone): string
    {
        if (! $this->isValidTimezone($timezone)) {
            throw new InvalidArgumentException("Unsupported timezone: {$timezone}");
        }

        Setting::withoutGlobalScopes()->updateOrCreate(
            ['tenant_id' => $tenantId, 'branch_id' => null, 'key' => self::TIMEZONE_SETTING_KEY],
            ['value' => ['value' => $timezone]],
        );

        return $timezone;
    }

    /** Convert a stored UTC timestamp to the tenant's local display time. */
    public function localize(?CarbonInterface $at, int $tenantId, ?int $branchId = null): ?CarbonImmutable
    {
        return $at ? CarbonImmutable::instance($at)->setTimezone($this->timezoneFor($tenantId, $branchId)) : null;
    }

    /**
     * A stored moment as the restaurant reads it: "Y-m-d H:i:s" in its own
     * timezone (APP_BUSINESS_TIMEZONE). Storage stays UTC; this is only how a
     * time leaves the API for the screens.
     */
    public static function localTime(?CarbonInterface $at): ?string
    {
        if ($at === null) {
            return null;
        }

        $tenantId = app(TenantContext::class)->id();
        $timezone = $tenantId ? app(self::class)->timezoneFor($tenantId) : self::defaultTimezone();

        return CarbonImmutable::instance($at)->setTimezone($timezone)->toDateTimeString();
    }

    /** The current local moment for a tenant/branch display or print payload. */
    public function nowFor(int $tenantId, ?int $branchId = null): CarbonImmutable
    {
        return CarbonImmutable::now($this->timezoneFor($tenantId, $branchId));
    }

    /**
     * Convert an inclusive local calendar-date range into UTC database bounds.
     * Timestamps remain UTC in storage; only the query boundary is localized.
     *
     * @return array{0:string,1:string}
     */
    public function utcRangeFor(int $tenantId, ?int $branchId, string $from, string $to): array
    {
        $timezone = $this->timezoneFor($tenantId, $branchId);

        return [
            CarbonImmutable::parse($from.' 00:00:00', $timezone)->utc()->toDateTimeString(),
            CarbonImmutable::parse($to.' 23:59:59', $timezone)->utc()->toDateTimeString(),
        ];
    }

    /**
     * Read the configured day-start time for a tenant/branch, falling back to
     * the tenant-wide setting and then the default. Reads without the tenant
     * global scope so it works from any context.
     */
    public function dayStartTimeFor(int $tenantId, ?int $branchId = null): string
    {
        $value = $this->settingValueFor($tenantId, $branchId, self::SETTING_KEY);

        // Setting value is cast to array; allow either a scalar or ['value' => ..].
        if (is_array($value)) {
            $value = $value['value'] ?? reset($value) ?: null;
        }

        return is_string($value) && $value !== '' ? $value : self::DEFAULT_DAY_START;
    }

    protected function settingValueFor(int $tenantId, ?int $branchId, string $key): mixed
    {
        $query = Setting::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('key', $key);

        if ($branchId !== null) {
            // Prefer the branch-specific value, then the tenant-wide one.
            $query->where(function ($q) use ($branchId) {
                $q->where('branch_id', $branchId)->orWhereNull('branch_id');
            })->orderByRaw('branch_id IS NULL');
        } else {
            $query->whereNull('branch_id');
        }

        $value = $query->value('value');

        return is_string($value) ? json_decode($value, true) : $value;
    }

    protected function isValidTimezone(string $timezone): bool
    {
        try {
            new DateTimeZone($timezone);

            return true;
        } catch (\Exception) {
            return false;
        }
    }

    /**
     * @return array{0:int,1:int}
     */
    private function parseTime(string $time): array
    {
        $parts = explode(':', $time);

        return [(int) ($parts[0] ?? 0), (int) ($parts[1] ?? 0)];
    }
}