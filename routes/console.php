<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Advance subscription/tenant billing states once a day.
Schedule::command('billing:process')->dailyAt('00:15')->withoutOverlapping();

// Phase 9: age out loyalty points that have passed their expiry date. Runs
// after billing so a nightly maintenance window handles both in one pass.
Schedule::command('loyalty:expire')->dailyAt('00:30')->withoutOverlapping();

// Phase 10: yesterday's trading summary for the owner. Runs after the nightly
// maintenance so the figures it reports are already settled.
Schedule::command('summary:daily')->dailyAt('06:00')->withoutOverlapping();

// Phase 11 hardening.
// Backups run in the quiet hour before the trading day starts.
Schedule::command('backup:run')->dailyAt('03:30')->withoutOverlapping();
// The silent failures — a dead printer, a stopped queue worker, unfiled fiscal
// invoices — surface every 15 minutes rather than at the end of the month.
Schedule::command('health:check')->everyFifteenMinutes()->withoutOverlapping();
