<?php

namespace App\Console\Commands;

use App\Models\Module;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\SubscriptionInvoice;
use App\Models\Tenant;
use App\Models\TenantModule;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

/**
 * Read-only diagnostics for the platform billing/module flow.
 *
 * This deliberately does not repair data. It reports the exact row, route,
 * migration, cache or deployment problem so production data is not changed
 * while investigating a failed subscription action.
 */
class DiagnoseBilling extends Command
{
    protected $signature = 'billing:diagnose
        {--tenant= : Check one tenant ID or slug only}
        {--plan= : Check one plan ID or slug only}
        {--url= : Also check the public URL, e.g. https://resto.sheraian.com}';

    protected $description = 'Diagnose billing, plans, modules, subscriptions, invoices and route deployment';

    /** @var array<int, string> */
    protected array $issues = [];

    /** @var array<int, string> */
    protected array $warnings = [];

    public function handle(): int
    {
        $this->newLine();
        $this->info('Billing diagnostics');
        $this->line('Read-only check; no database rows or cache entries will be changed.');
        $this->line('Time: ' . now()->toIso8601String());

        $this->checkRuntime();
        $this->checkRoutes();

        if (!$this->checkSchema()) {
            $this->summary();

            return self::FAILURE;
        }

        $this->checkModules();
        $this->checkPlans();
        $this->checkSubscriptionsAndInvoices();

        if ($url = $this->option('url')) {
            $this->checkPublicUrl((string) $url);
            $this->checkFrontend((string) $url);
        }

        $this->summary();

        return $this->issues === [] ? self::SUCCESS : self::FAILURE;
    }

    protected function checkRuntime(): void
    {
        $this->section('Runtime and database');
        $this->line('Environment: ' . app()->environment());
        $this->line('Database: ' . DB::connection()->getDatabaseName() . ' (' . DB::connection()->getDriverName() . ')');
        $this->line('Config cached: ' . ($this->cached('configurationIsCached') ? 'yes' : 'no'));
        $this->line('Routes cached: ' . ($this->cached('routesAreCached') ? 'yes' : 'no'));

        $manifest = public_path('build/manifest.json');
        if (is_file($manifest)) {
            $this->ok('Frontend build manifest exists: ' . $manifest);
        } else {
            $this->issue('Frontend build manifest is missing: ' . $manifest . '. Run npm run build.');
        }
    }

    protected function checkRoutes(): void
    {
        $this->section('Local Laravel routes');

        $routes = [
            ['GET', '/api/platform/modules'],
            ['GET', '/api/platform/plans'],
            ['PUT', '/api/platform/plans/{plan}'],
            ['POST', '/api/platform/tenants/{id}/subscription'],
            ['POST', '/api/platform/tenants/{id}/subscription/renew'],
            ['GET', '/api/platform/tenants/{id}/invoices'],
        ];

        foreach ($routes as [$method, $uri]) {
            $found = collect(Route::getRoutes()->getRoutes())->contains(function ($route) use ($method, $uri) {
                return '/' . $route->uri() === $uri && in_array($method, $route->methods(), true);
            });

            if ($found) {
                $this->ok("{$method} {$uri}");
            } else {
                $this->issue("Missing route: {$method} {$uri}. The running application is not using the expected routes/api.php.");
            }
        }
    }

    protected function checkSchema(): bool
    {
        $this->section('Billing schema');
        $tables = [
            'plans',
            'plan_features',
            'modules',
            'plan_module',
            'subscriptions',
            'subscription_invoices',
            'tenant_modules',
        ];
        $missing = false;

        foreach ($tables as $table) {
            if (Schema::hasTable($table)) {
                $this->ok("Table {$table}");
            } else {
                $this->issue("Missing table {$table}. Run php artisan migrate --force.");
                $missing = true;
            }
        }

        $columns = [
            'plans' => ['price_yearly', 'has_trial', 'is_popular'],
            'subscriptions' => ['code', 'billing_cycle', 'price', 'expired_at', 'created_by'],
            'subscription_invoices' => ['status', 'period_start', 'period_end', 'issued_at', 'due_at', 'paid_at'],
        ];
        foreach ($columns as $table => $names) {
            if (!Schema::hasTable($table)) {
                continue;
            }
            foreach ($names as $column) {
                if (Schema::hasColumn($table, $column)) {
                    continue;
                }
                $this->issue("Missing column {$table}.{$column}. The billing migration is incomplete.");
                $missing = true;
            }
        }

        return !$missing;
    }

    protected function checkModules(): void
    {
        $this->section('Modules and plan pivot');
        $configured = collect((array) config('billing.modules'))->pluck('slug')->values();
        $stored = Module::query()->pluck('slug');
        $missing = $configured->diff($stored);
        $unexpected = $stored->diff($configured);
        $inactive = Module::where('is_active', false)->pluck('slug');

        $this->line('Stored modules: ' . Module::count() . ' (' . Module::where('is_active', true)->count() . ' active)');
        $this->line('Plan-module rows: ' . DB::table('plan_module')->count());

        if ($missing->isNotEmpty()) {
            $this->issue('Modules missing from database: ' . $missing->implode(', ') . '. Run php artisan modules:sync.');
        } else {
            $this->ok('All configured modules exist in the database.');
        }

        if ($unexpected->isNotEmpty()) {
            $this->warning('Database contains modules no longer in config: ' . $unexpected->implode(', '));
        }
        if ($inactive->isNotEmpty()) {
            $this->warning('Inactive modules: ' . $inactive->implode(', '));
        }

        $duplicates = DB::table('plan_module')
            ->select('plan_id', 'module_id', DB::raw('COUNT(*) AS n'))
            ->groupBy('plan_id', 'module_id')
            ->having('n', '>', 1)
            ->get();
        if ($duplicates->isNotEmpty()) {
            $this->issue('Duplicate plan_module rows found: ' . $duplicates->count());
        }
    }

    protected function checkPlans(): void
    {
        $this->section('Plans, limits and saved modules');
        $query = Plan::with(['features', 'modules'])->withCount('subscriptions')->ordered();
        $filter = $this->option('plan');
        if ($filter !== null && $filter !== '') {
            $query->where(fn($q) => $q->where('id', $filter)->orWhere('slug', $filter));
        }
        $plans = $query->get();

        if ($plans->isEmpty()) {
            $this->issue('No matching plans found.');

            return;
        }

        foreach ($plans as $plan) {
            $limits = $plan->featureMap();
            $missingLimits = collect((array) config('billing.limits'))
                ->reject(fn($key) => array_key_exists($key, $limits))
                ->values();
            $modules = $plan->modules->pluck('slug')->values();

            $this->line(sprintf(
                'Plan #%d %s: modules=[%s], limits=%s, subscriptions=%d',
                $plan->id,
                $plan->slug,
                $modules->implode(', ') ?: 'none',
                json_encode($limits),
                $plan->subscriptions_count ?? 0,
            ));

            if ($missingLimits->isNotEmpty()) {
                $this->issue("Plan #{$plan->id} ({$plan->slug}) is missing limits: " . $missingLimits->implode(', ') . '. The UI will treat them as unlimited.');
            }

            $corePivoted = $plan->modules->where('is_core', true)->pluck('slug');
            if ($corePivoted->isNotEmpty()) {
                $this->warning("Plan #{$plan->id} stores core modules in plan_module: " . $corePivoted->implode(', ') . '. Core modules should be implied, not selected.');
            }
        }
    }

    protected function checkSubscriptionsAndInvoices(): void
    {
        $this->section('Subscriptions, invoices and tenant modules');
        $tenantFilter = $this->option('tenant');
        $tenantIds = null;

        if ($tenantFilter !== null && $tenantFilter !== '') {
            $tenant = Tenant::withTrashed()
                ->where('id', $tenantFilter)
                ->orWhere('slug', $tenantFilter)
                ->first();
            if (!$tenant) {
                $this->issue("Tenant '{$tenantFilter}' was not found.");

                return;
            }
            $tenantIds = collect([$tenant->id]);
            $this->line("Checking tenant #{$tenant->id} {$tenant->slug}");
        }

        $subscriptionsQuery = Subscription::withoutGlobalScopes()->with('plan')->latest('id');
        $invoicesQuery = SubscriptionInvoice::withoutGlobalScopes()->with(['plan', 'subscription'])->latest('id');
        if ($tenantIds) {
            $subscriptionsQuery->whereIn('tenant_id', $tenantIds);
            $invoicesQuery->whereIn('tenant_id', $tenantIds);
        }
        $subscriptions = $subscriptionsQuery->get();
        $invoices = $invoicesQuery->get();

        $this->line("Subscriptions: {$subscriptions->count()} | Invoices: {$invoices->count()}");
        $this->checkSubscriptionRows($subscriptions);
        $this->checkInvoiceRows($invoices, $subscriptions);
        $this->checkTenantModuleRows($subscriptions, $tenantIds);
    }

    /** @param Collection<int, Subscription> $subscriptions */
    protected function checkSubscriptionRows(Collection $subscriptions): void
    {
        $knownStatuses = [
            Subscription::STATUS_TRIALING,
            Subscription::STATUS_ACTIVE,
            Subscription::STATUS_GRACE,
            Subscription::STATUS_EXPIRED,
            Subscription::STATUS_SUSPENDED,
            Subscription::STATUS_CANCELLED,
        ];
        $knownCycles = Subscription::cycles();

        foreach ($subscriptions->groupBy('tenant_id') as $tenantId => $rows) {
            $current = $rows->reject(fn(Subscription $s) => $s->status === Subscription::STATUS_CANCELLED);
            if ($current->count() > 1) {
                $this->issue("Tenant #{$tenantId} has {$current->count()} non-cancelled subscriptions. Only the newest one should be current.");
            }
        }

        foreach ($subscriptions as $subscription) {
            $planName = $subscription->plan?->slug ?: 'missing-plan';
            $this->line(sprintf(
                'Subscription #%d tenant=%d plan=%s status=%s cycle=%s price=%s',
                $subscription->id,
                $subscription->tenant_id,
                $planName,
                $subscription->status,
                $subscription->billing_cycle ?: 'NULL',
                $subscription->price?->paisa === null ? 'NULL' : $subscription->price->paisa,
            ));

            if (!in_array($subscription->status, $knownStatuses, true)) {
                $this->issue("Subscription #{$subscription->id} has unknown status '{$subscription->status}'.");
            }
            if (!$subscription->plan) {
                $this->issue("Subscription #{$subscription->id} points to a missing plan #{$subscription->plan_id}.");
            }
            if (!$subscription->code) {
                $this->issue("Subscription #{$subscription->id} has code=NULL. The subscription migration or old data is incomplete.");
            }
            if (!in_array($subscription->billing_cycle, $knownCycles, true)) {
                $this->issue("Subscription #{$subscription->id} has invalid billing_cycle '{$subscription->billing_cycle}'.");
            }
            if ($subscription->price === null) {
                $this->issue("Subscription #{$subscription->id} has price=NULL.");
            }
            if (in_array($subscription->status, [Subscription::STATUS_TRIALING, Subscription::STATUS_ACTIVE, Subscription::STATUS_GRACE], true)) {
                if (!$subscription->current_period_start) {
                    $this->issue("Live subscription #{$subscription->id} has current_period_start=NULL.");
                }
                if (!$subscription->current_period_end) {
                    $this->issue("Live subscription #{$subscription->id} has current_period_end=NULL.");
                }
            }
        }
    }

    /**
     * @param Collection<int, SubscriptionInvoice> $invoices
     * @param Collection<int, Subscription> $subscriptions
     */
    protected function checkInvoiceRows(Collection $invoices, Collection $subscriptions): void
    {
        foreach ($invoices as $invoice) {
            if (
                !in_array($invoice->status, [
                    SubscriptionInvoice::STATUS_PENDING,
                    SubscriptionInvoice::STATUS_PAID,
                    SubscriptionInvoice::STATUS_OVERDUE,
                    SubscriptionInvoice::STATUS_VOID,
                ], true)
            ) {
                $this->issue("Invoice #{$invoice->id} has unknown status '{$invoice->status}'.");
            }

            foreach (['number', 'period_start', 'period_end', 'issued_at'] as $field) {
                if ($invoice->{$field} === null || $invoice->{$field} === '') {
                    $this->issue("Invoice #{$invoice->id} is missing {$field}.");
                }
            }

            if ($invoice->status === SubscriptionInvoice::STATUS_PAID && $invoice->paid_at === null) {
                $this->issue("Invoice #{$invoice->id} is marked paid but paid_at is NULL.");
            }
            if ($invoice->status === SubscriptionInvoice::STATUS_PENDING && $invoice->paid_at === null) {
                $this->warning("Invoice #{$invoice->id} is pending and paid_at is NULL. This is normal only if payment has not been recorded.");
            }

            if ($invoice->subscription_id && !$subscriptions->contains('id', $invoice->subscription_id)) {
                $subscription = Subscription::withoutGlobalScopes()->find($invoice->subscription_id);
                if (!$subscription) {
                    $this->issue("Invoice #{$invoice->id} points to missing subscription #{$invoice->subscription_id}.");
                }
            }
        }

        foreach ($subscriptions->filter(fn(Subscription $s) => ($s->price?->paisa ?? 0) > 0) as $subscription) {
            $paid = $invoices->where('subscription_id', $subscription->id)
                ->where('status', SubscriptionInvoice::STATUS_PAID)
                ->isNotEmpty();
            if (!$paid) {
                $this->issue("Paid subscription #{$subscription->id} has no paid invoice. Check subscription_invoices.");
            }
        }
    }

    /**
     * @param Collection<int, Subscription> $subscriptions
     * @param Collection<int, int>|null $tenantIds
     */
    protected function checkTenantModuleRows(Collection $subscriptions, ?Collection $tenantIds): void
    {
        $live = $subscriptions->filter(fn(Subscription $s) => $s->grantsAccess() && $s->plan);
        foreach ($live as $subscription) {
            $expected = collect($subscription->plan->moduleSlugs())->sort()->values();
            $actual = TenantModule::where('tenant_id', $subscription->tenant_id)
                ->where('is_enabled', true)
                ->with('module')
                ->get()
                ->filter(fn(TenantModule $row) => $row->module?->is_active)
                ->map(fn(TenantModule $row) => $row->module->slug)
                ->sort()
                ->values();

            $missing = $expected->diff($actual);
            if ($missing->isNotEmpty()) {
                $this->warning("Tenant #{$subscription->tenant_id} subscription #{$subscription->id} projection is missing: " . $missing->implode(', ') . '. Run modules:sync --tenants.');
            }
        }

        if (!$tenantIds) {
            return;
        }

        $this->line('Tenant-module rows for selected tenant: ' . TenantModule::whereIn('tenant_id', $tenantIds)->count());
    }

    protected function checkPublicUrl(string $baseUrl): void
    {
        $this->section('Public URL route check');
        $url = rtrim($baseUrl, '/') . '/api/platform/modules';

        try {
            $response = Http::acceptJson()->timeout(15)->get($url);
            $status = $response->status();
            $this->line("GET {$url} -> {$status}");

            if ($status === 404) {
                $this->issue("Public URL returns 404 for {$url}. The web server is using an old/different Laravel release or route cache.");
            } elseif (in_array($status, [401, 403], true)) {
                $this->ok('Public route exists and is protected by authentication.');
            } elseif ($status >= 200 && $status < 300) {
                $this->ok('Public route exists and returned successfully.');
            } else {
                $this->warning("Public route exists but returned HTTP {$status}. Response: " . str($response->body())->limit(180));
            }
        } catch (\Throwable $e) {
            $this->issue('Could not reach public URL: ' . $e->getMessage());
        }
    }

    protected function checkFrontend(string $baseUrl): void
    {
        $this->section('Public frontend deployment');
        $baseUrl = rtrim($baseUrl, '/');

        try {
            $response = Http::accept('text/html')->timeout(15)->get($baseUrl . '/');
            $status = $response->status();
            $this->line("GET {$baseUrl}/ -> {$status}");

            if ($status < 200 || $status >= 400) {
                $this->issue("Public frontend returned HTTP {$status}.");

                return;
            }

            preg_match_all(
                '~(?:src|href)\s*=\s*["\']([^"\']+)["\']~i',
                $response->body(),
                $matches,
            );

            $assets = collect($matches[1] ?? [])
                ->filter(fn(string $asset) => str_contains($asset, '/build/') || str_contains($asset, '/assets/'))
                ->unique()
                ->take(10);

            if ($assets->isEmpty()) {
                $this->issue('Public frontend HTML does not reference compiled /build/ or /assets/ files. The deployed frontend may be missing or stale.');

                return;
            }

            $this->ok("Public frontend references {$assets->count()} compiled asset(s).");
            foreach ($assets as $asset) {
                $assetUrl = $this->assetUrl($baseUrl, $asset);
                $assetResponse = Http::timeout(15)->get($assetUrl);
                if ($assetResponse->successful()) {
                    $this->ok("Asset {$asset} -> {$assetResponse->status()}");
                } else {
                    $this->issue("Frontend asset {$assetUrl} returned HTTP {$assetResponse->status()}.");
                }
            }

            $this->line('Frontend asset checks do not authenticate a tenant or verify rendered tenant data; use the browser Network tab for that final check.');
        } catch (\Throwable $e) {
            $this->issue('Could not check public frontend: ' . $e->getMessage());
        }
    }

    protected function assetUrl(string $baseUrl, string $asset): string
    {
        if (str_starts_with($asset, 'http://') || str_starts_with($asset, 'https://')) {
            return $asset;
        }

        if (str_starts_with($asset, '//')) {
            return (string) parse_url($baseUrl, PHP_URL_SCHEME) . ':' . $asset;
        }

        return str_starts_with($asset, '/')
            ? $baseUrl . $asset
            : $baseUrl . '/' . ltrim($asset, '/');
    }

    protected function cached(string $method): bool
    {
        return method_exists(app(), $method) ? (bool) app()->{$method}() : false;
    }

    protected function section(string $title): void
    {
        $this->newLine();
        $this->line('<fg=cyan;options=bold>' . $title . '</>');
    }

    protected function ok(string $message): void
    {
        $this->line('<fg=green>OK</> ' . $message);
    }

    protected function warning(string $message): void
    {
        $this->warnings[] = $message;
        $this->line('<fg=yellow>WARNING</> ' . $message);
    }

    protected function issue(string $message): void
    {
        $this->issues[] = $message;
        $this->line('<fg=red>ISSUE</> ' . $message);
    }

    protected function summary(): void
    {
        $this->newLine();
        if ($this->issues === [] && $this->warnings === []) {
            $this->info('RESULT: no billing issues found.');

            return;
        }

        $this->line(sprintf(
            'RESULT: %d issue(s), %d warning(s). Exit code: %d',
            count($this->issues),
            count($this->warnings),
            $this->issues === [] ? 0 : 1,
        ));
    }
}
