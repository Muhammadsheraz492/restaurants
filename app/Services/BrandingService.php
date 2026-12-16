<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\Tenant;
use App\Support\TenantContext;

/**
 * How a tenant makes the software look like THEIR restaurant: the logo, the
 * colours the whole app is painted in, and the wording on the receipt.
 *
 * Theme branding remains tenant-wide. Receipt wording may override the tenant
 * default per branch, using the existing `settings.branch_id` column. Two keys
 * are used:
 *
 *   branding → { business_name, logo_path, primary_color, accent_color }
 *   receipt  → { header_lines[], footer_lines[], footer, show_logo, show_branch, show_address, show_phone }
 *
 * Colours are stored as plain #RRGGBB because that is what a colour picker
 * speaks. The SPA converts them to the HSL triples the CSS variables want, so
 * one saved value repaints every button, badge and sidebar row at once.
 */
class BrandingService
{
    public const KEY_BRANDING = 'branding';
    public const KEY_RECEIPT = 'receipt';

    /** The shipped palette — these are the values baked into resources/css/app.css. */
    public const DEFAULT_PRIMARY = '#F2542D';
    public const DEFAULT_ACCENT = '#F2542D';

    public function __construct(
        protected ImageStorageService $images,
        protected TenantContext $tenant,
    ) {
    }

    /**
     * Everything the SPA needs to paint itself, resolved against the defaults.
     * Sent with /auth/me so the theme is applied on the first render rather
     * than flashing the stock purple and then repainting.
     *
     * @return array<string, mixed>
     */
    public function branding(?int $tenantId = null): array
    {
        $stored = $this->read(self::KEY_BRANDING, $tenantId);
        $logoPath = $stored['logo_path'] ?? null;

        return [
            // What the guest reads at the top of the receipt. Defaults to the
            // tenant's own name, but is editable because the name on the
            // account and the name over the door are often not the same.
            'business_name' => $this->businessName($stored['business_name'] ?? null, $tenantId),
            'logo_path' => $logoPath,
            'logo_url' => $logoPath ? $this->images->url($logoPath) : null,
            'primary_color' => $this->colour($stored['primary_color'] ?? null, self::DEFAULT_PRIMARY),
            'accent_color' => $this->colour($stored['accent_color'] ?? null, self::DEFAULT_ACCENT),
        ];
    }

    /**
     * Receipt wording. `header_lines` are free extra lines under the branch
     * name — an NTN, a slogan, a delivery number — because what a restaurant
     * must legally print varies and hard-coding fields would never cover it.
     *
     * @return array<string, mixed>
     */
    public function receipt(?int $tenantId = null, ?int $branchId = null): array
    {
        $stored = $this->read(self::KEY_RECEIPT, $tenantId, $branchId);

        return [
            'header_lines' => array_values(array_filter(
                (array) ($stored['header_lines'] ?? []),
                fn ($line) => trim((string) $line) !== '',
            )),
            // Each footer line prints on its own row. Older settings stored a
            // single `footer` string, so that becomes the one line when no
            // list was ever saved. `footer` stays as the first line for
            // anything still reading the single value.
            'footer_lines' => $footerLines = $this->footerLines($stored),
            'footer' => $footerLines[0] ?? '',
            'show_logo' => (bool) ($stored['show_logo'] ?? true),
            // A one-branch restaurant has no use for "Main Branch" under its name.
            'show_branch' => (bool) ($stored['show_branch'] ?? true),
            'show_address' => (bool) ($stored['show_address'] ?? true),
            'show_phone' => (bool) ($stored['show_phone'] ?? true),
        ];
    }

    /**
     * Save branding. Only the keys present are touched, so saving a colour from
     * the theme picker cannot wipe a logo uploaded on the same screen.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public function saveBranding(array $values): array
    {
        $current = $this->read(self::KEY_BRANDING);

        foreach (['business_name', 'logo_path', 'primary_color', 'accent_color'] as $key) {
            if (! array_key_exists($key, $values)) {
                continue;
            }

            // Colours are validated on the way IN as well as on the way out.
            // The request layer already rejects anything that is not a hex
            // triple, but this value ends up inside a CSS variable, so a bad
            // one must never be able to reach the settings table at all.
            $current[$key] = str_ends_with($key, '_color')
                ? $this->colour($values[$key], $key === 'primary_color' ? self::DEFAULT_PRIMARY : self::DEFAULT_ACCENT)
                : $values[$key];
        }

        $this->write(self::KEY_BRANDING, $current);

        return $this->branding();
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public function saveReceipt(array $values, ?int $branchId = null): array
    {
        $current = $this->read(self::KEY_RECEIPT, null, $branchId);

        foreach (['header_lines', 'footer', 'footer_lines', 'show_logo', 'show_branch', 'show_address', 'show_phone'] as $key) {
            if (array_key_exists($key, $values)) {
                $current[$key] = $values[$key];
            }
        }

        // Keep the list and the single value in step, whichever was sent.
        if (array_key_exists('footer_lines', $values)) {
            $current['footer_lines'] = $this->cleanLines($values['footer_lines']);
            $current['footer'] = $current['footer_lines'][0] ?? '';
        } elseif (array_key_exists('footer', $values)) {
            $current['footer_lines'] = $this->cleanLines([$values['footer']]);
        }

        $this->write(self::KEY_RECEIPT, $current, $branchId);

        return $this->receipt(null, $branchId);
    }

    /**
     * @param  array<string, mixed>  $stored
     * @return array<int, string>
     */
    protected function footerLines(array $stored): array
    {
        if (array_key_exists('footer_lines', $stored) && is_array($stored['footer_lines'])) {
            return $this->cleanLines($stored['footer_lines']);
        }

        return $this->cleanLines([$stored['footer'] ?? (string) config('pos.receipt.footer', 'Thank you!')]);
    }

    /** @return array<int, string> */
    protected function cleanLines(mixed $lines): array
    {
        return array_values(array_filter(
            array_map(fn ($line) => trim((string) $line), (array) $lines),
            fn ($line) => $line !== '',
        ));
    }

    /** Put the colours back to the shipped palette, keeping the logo. */
    public function resetColours(): array
    {
        return $this->saveBranding([
            'primary_color' => self::DEFAULT_PRIMARY,
            'accent_color' => self::DEFAULT_ACCENT,
        ]);
    }

    /**
     * The trading name: what was configured, else the tenant's own name, else
     * the application name. Never empty — it is the receipt's title.
     */
    protected function businessName(?string $stored, ?int $tenantId): string
    {
        $stored = trim((string) $stored);
        if ($stored !== '') {
            return $stored;
        }

        $tenantId ??= $this->tenant->id();
        $name = $tenantId ? Tenant::withoutGlobalScopes()->find($tenantId)?->name : null;

        return $name ?: (string) config('app.name');
    }

    /**
     * A stored colour is only trusted if it is a real hex triple — the value
     * is injected into a CSS variable, so anything else is rejected outright
     * rather than reaching the stylesheet.
     */
    protected function colour(?string $value, string $fallback): string
    {
        $value = strtoupper(trim((string) $value));

        return preg_match('/^#[0-9A-F]{6}$/', $value) === 1 ? $value : $fallback;
    }

    /** @return array<string, mixed> */
    protected function read(string $key, ?int $tenantId = null, ?int $branchId = null): array
    {
        $tenantId ??= $this->tenant->id();
        if ($tenantId === null) {
            return [];
        }

        // withoutGlobalScopes + an explicit tenant id: this is also called from
        // /auth/me, which runs before the tenant scope is established.
        $row = Setting::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where(function ($query) use ($branchId) {
                $query->whereNull('branch_id');
                if ($branchId !== null) {
                    $query->orWhere('branch_id', $branchId);
                }
            })
            ->where('key', $key)
            ->when($branchId !== null, fn ($query) => $query->orderByRaw('branch_id IS NULL'))
            ->first();

        return (array) ($row?->value ?? []);
    }

    /** @param  array<string, mixed>  $value */
    protected function write(string $key, array $value, ?int $branchId = null): void
    {
        $tenantId = $this->tenant->id();
        if ($tenantId === null) {
            return;
        }

        Setting::withoutGlobalScopes()->updateOrCreate(
            ['tenant_id' => $tenantId, 'branch_id' => $branchId, 'key' => $key],
            ['value' => $value],
        );
    }
}
