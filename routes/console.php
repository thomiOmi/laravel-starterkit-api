<?php

declare(strict_types=1);

use Illuminate\Console\Command;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function (): void {
    /** @var Command $this */
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('sanctum:prune-expired --hours=24')->daily();
Schedule::command('queue:prune-failed --hours=168')->dailyAt('04:00');
Schedule::command('auth:clear-resets')->everyFifteenMinutes();
// Dry-run for orphans by default: reports orphan media files without deleting. Add --force only after reviewing the report.
// Derived on-demand conversions are regenerable cache, so expired ones are pruned automatically.
Schedule::command('media:cleanup --prune-derived --force-prune-derived')->dailyAt('03:00')->withoutOverlapping();
