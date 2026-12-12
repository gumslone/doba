<?php

declare(strict_types=1);

use App\Support\Demo\Demo;
use App\Support\Scheduling\CatchUp;
use App\Support\Scheduling\Heartbeat;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

/*
| The per-install scheduler (§15). One cron line on the host runs
| `php artisan schedule:run` every minute; everything below hangs off it.
| Where no cron exists, RunSchedulerWhenIdle runs it from visitor traffic.
| More entries join as their subsystems land: holds:release (every minute),
| channels:sync (every 15 min), availability:reconcile (nightly), backups.
*/

// First, so it beats even when a later entry throws: the proof that
// something is running this file, and whether it was cron or a visitor.
Schedule::call(static fn () => Heartbeat::beat())->everyMinute()->name('doba:heartbeat');

Schedule::command('holds:release')->everyMinute();
Schedule::command('channels:sync')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('availability:extend')->dailyAt('02:00');

// Proves nightly that `booked` and `held` still match the bookings behind
// them. --fix because these columns are defined as caches of those rows,
// so recomputing them cannot lose anything — but every correction is
// logged at error level, since drift means a bug already happened.
Schedule::command('availability:reconcile --fix')->dailyAt('02:30')->withoutOverlapping();
Schedule::command('doba:sitemap')->dailyAt('03:00');

// On by default. A hotel that never once thought about backups is exactly
// the hotel that needs them; leave DOBA_BACKUP_AT empty to opt out.
// Not on a public demo: its database is other visitors' typing, wiped
// every night anyway, and a backup there is only something to download.
if (! Demo::enabled() && ($backupAt = config('doba.backups.nightly_at')) !== null && $backupAt !== '') {
    Schedule::command('doba:backup')->dailyAt((string) $backupAt)->withoutOverlapping();
}
Schedule::command('doba:images')->dailyAt('03:30');

// Nightly, and only when the hotel has opted in (§21). A property that
// changes its photos and never says so sits in the directory looking like
// it did last year.
Schedule::command('doba:directory:announce')->dailyAt('04:00')->withoutOverlapping();

// Pre-arrival and post-stay mail (§13). After the reconciler and before
// business hours: the balance a pre-arrival mail quotes should be the
// audited one.
Schedule::command('doba:guest-mail')->dailyAt('08:00')->withoutOverlapping();

// The unfinished-booking reminder (§13). The command is a no-op unless the
// hotel switched it on; it runs often because "an hour later" is the point.
Schedule::command('doba:recovery-mail')->everyTenMinutes()->withoutOverlapping();

// The retention clock (§14): weekly, because the obligation is "not
// longer than needed", not "at midnight sharp".
Schedule::command('doba:guests:anonymise')->weeklyOn(1, '04:30')->withoutOverlapping();

// The public demo rebuilds itself every night (§22): whatever a visitor
// did to it is gone by breakfast. Registered only where DOBA_DEMO is on,
// and the command itself refuses anywhere else.
if (Demo::enabled()) {
    Schedule::command('doba:demo:reset')->dailyAt((string) config('doba.demo.reset_at', '04:00'))->withoutOverlapping();
}

// The API request log is for looking at last week, not for keeping:
// nothing ever emptied it.
Schedule::call(static fn () => DB::table('api_request_logs')->where('created_at', '<', now()->subDays(30))->delete())
    ->dailyAt('04:15')
    ->name('doba:api-log-prune');

// Last, so it sends what the entries above queued in this same minute.
// The worker for a host that cannot keep one running (§15): retries,
// delayed webhook deliveries, and anything a request did not get to.
// Where a real worker runs, it finds the queue already empty.
if (config('queue.default') === 'database') {
    Schedule::command('queue:work --stop-when-empty --sleep=0 --max-time=50 --tries=3 --backoff=60')
        ->everyMinute()
        ->withoutOverlapping(5);
}

// Every task writes down that it ran, whoever ran it. On a host with no
// cron the schedule is run from visitor traffic, and that runner asks
// "what has come due since it last ran" — which it can only answer if a
// real cron's runs are on record too (see App\Support\Scheduling\CatchUp).
foreach (Schedule::events() as $event) {
    $event->after(static function () use ($event): void {
        Heartbeat::ran(CatchUp::key($event));
    });
}
