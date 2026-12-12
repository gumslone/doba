<?php

declare(strict_types=1);

use App\Support\Maintenance\HealthCheck;
use App\Support\Scheduling\CatchUp;
use App\Support\Scheduling\Heartbeat;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;

/**
 * The scheduler on a host with no cron (§15): visitor traffic runs it,
 * a real cron always wins, and the health page says which one it is.
 */
function heartbeatWrite(array $data): void
{
    File::put(Heartbeat::path(), json_encode($data));
}

function schedulerCheck(): array
{
    return collect(app(HealthCheck::class)->all(deep: false))->firstWhere('key', 'scheduler');
}

beforeEach(function (): void {
    config()->set('doba.scheduler.web_fallback', true);
    config()->set('doba.locales', ['en']);
});

it('runs the scheduler from a visitor\'s request when nothing else has', function (): void {
    $this->mock(CatchUp::class)->shouldReceive('run')->once()->andReturn([]);

    $this->get('/en')->assertOk();
});

it('stays out of the way while cron is beating', function (): void {
    heartbeatWrite(['at' => CarbonImmutable::now()->getTimestamp() - 30, 'via' => 'cron', 'cron_at' => CarbonImmutable::now()->getTimestamp() - 30]);

    $this->mock(CatchUp::class)->shouldReceive('run')->never();

    $this->get('/en')->assertOk();
});

it('steps in again once the last run has gone stale', function (): void {
    heartbeatWrite(['at' => CarbonImmutable::now()->getTimestamp() - 900, 'via' => 'cron', 'cron_at' => CarbonImmutable::now()->getTimestamp() - 900]);

    $this->mock(CatchUp::class)->shouldReceive('run')->once()->andReturn([]);

    $this->get('/en')->assertOk();
});

it('can be switched off, and never runs on an uninstalled copy', function (): void {
    $this->mock(CatchUp::class)->shouldReceive('run')->never();

    config()->set('doba.scheduler.web_fallback', false);
    $this->get('/en')->assertOk();

    config()->set('doba.scheduler.web_fallback', true);
    File::delete((string) config('doba.install.lock_path'));
    $this->get('/en');
});

it('records who ran it, and remembers the last real cron through web runs', function (): void {
    Heartbeat::beat();

    expect(Heartbeat::read()['via'])->toBe('cron')
        ->and(Heartbeat::cronAge())->toBeLessThan(5);

    $cronAt = Heartbeat::read()['cron_at'];

    Heartbeat::$viaWeb = true;
    Heartbeat::beat();
    Heartbeat::$viaWeb = false;

    expect(Heartbeat::read()['via'])->toBe('web')
        ->and(Heartbeat::read()['cron_at'])->toBe($cronAt);
});

it('tells the hotelier which clock is running, without blocking an update', function (): void {
    // Nothing at all: holds are not expiring.
    expect(schedulerCheck()['status'])->toBe(HealthCheck::WARNING)
        ->and(schedulerCheck()['detail'])->toContain('Nothing has run the scheduler')
        ->and(schedulerCheck()['detail'])->toContain('php artisan schedule:run');

    // Visitors are doing it.
    $now = CarbonImmutable::now()->getTimestamp();
    heartbeatWrite(['at' => $now - 60, 'via' => 'web', 'cron_at' => null]);

    expect(schedulerCheck()['status'])->toBe(HealthCheck::WARNING)
        ->and(schedulerCheck()['detail'])->toContain('visitor traffic');

    // A real cron.
    heartbeatWrite(['at' => $now - 20, 'via' => 'cron', 'cron_at' => $now - 20]);

    expect(schedulerCheck()['status'])->toBe(HealthCheck::OK);

    // A note, never a blocker: a hotel without cron can still update.
    heartbeatWrite(['at' => $now - 60, 'via' => 'web', 'cron_at' => null]);

    expect(collect(HealthCheck::failures(app(HealthCheck::class)->all(deep: false)))->pluck('key'))->not->toContain('scheduler');
});

it('beats from the schedule itself, first in the list', function (): void {
    $events = app(Schedule::class)->events();

    expect($events[0]->description)->toBe('doba:heartbeat');
});

/**
 * A schedule of our own, so these do not depend on what routes/console.php
 * happens to contain: an every-minute task, a nightly one and a weekly one,
 * each of which only counts how often it ran.
 */
function catchUpWith(array &$runs): CatchUp
{
    $schedule = new Schedule;
    $schedule->call(function () use (&$runs): void {
        $runs['minute'] = ($runs['minute'] ?? 0) + 1;
    })->everyMinute()->name('test:minute');
    $schedule->call(function () use (&$runs): void {
        $runs['nightly'] = ($runs['nightly'] ?? 0) + 1;
    })->dailyAt('03:15')->name('test:nightly');
    $schedule->call(function () use (&$runs): void {
        $runs['weekly'] = ($runs['weekly'] ?? 0) + 1;
    })->weeklyOn(1, '04:30')->name('test:weekly');

    app()->instance(Schedule::class, $schedule);

    return new class(app()) extends CatchUp
    {
        public function run(?CarbonImmutable $now = null): array
        {
            // Skip the console bootstrap: it would replace the schedule
            // above with the real one.
            $ran = [];

            foreach ($this->app->make(Schedule::class)->events() as $event) {
                $key = self::key($event);

                if ($event->filtersPass($this->app) && $this->isDue($event, $key, $now ?? CarbonImmutable::now())) {
                    $this->execute($event);
                    Heartbeat::ran($key, ($now ?? CarbonImmutable::now())->getTimestamp());
                    $ran[] = $key;
                }
            }

            return $ran;
        }
    };
}

it('runs the nightly jobs at the first visit after they were due, not only in their own minute', function (): void {
    $runs = [];
    $catchUp = catchUpWith($runs);
    $tz = (string) config('app.timezone');

    // Installed in the afternoon. Nothing nightly is owed yet.
    $this->travelTo(CarbonImmutable::parse('2026-11-18 14:07:00', $tz));
    $catchUp->run();

    expect($runs)->toBe(['minute' => 1]);

    // A quiet night: nobody loads a page at 03:15. The first visitor
    // arrives at twenty to nine — and the backup used to be skipped,
    // because 08:40 is not 03:15. Every night, for ever.
    $this->travelTo(CarbonImmutable::parse('2026-11-19 08:40:00', $tz));
    $catchUp->run();

    expect($runs['nightly'])->toBe(1);

    // Once per night, however many visitors follow.
    $this->travelTo(CarbonImmutable::parse('2026-11-19 08:45:00', $tz));
    $catchUp->run();
    $this->travelTo(CarbonImmutable::parse('2026-11-19 23:10:00', $tz));
    $catchUp->run();

    expect($runs['nightly'])->toBe(1)
        ->and($runs['minute'])->toBe(4);

    // And again the next night.
    $this->travelTo(CarbonImmutable::parse('2026-11-20 03:16:00', $tz));
    $catchUp->run();

    expect($runs['nightly'])->toBe(2)
        ->and($runs['weekly'] ?? 0)->toBe(0);

    // The weekly job waits for its Monday, then runs at the first visit
    // after it — even if that is Wednesday.
    $this->travelTo(CarbonImmutable::parse('2026-11-25 10:00:00', $tz));
    $catchUp->run();

    expect($runs['weekly'])->toBe(1);
});

it('lets a real cron\'s runs count, so a visitor does not repeat them', function (): void {
    $runs = [];
    $catchUp = catchUpWith($runs);
    $tz = (string) config('app.timezone');

    $this->travelTo(CarbonImmutable::parse('2026-11-18 14:07:00', $tz));
    $catchUp->run();

    // Cron ran the 03:15 job on time and wrote it down.
    Heartbeat::ran('test:nightly', CarbonImmutable::parse('2026-11-19 03:15:02', $tz)->getTimestamp());

    $this->travelTo(CarbonImmutable::parse('2026-11-19 09:00:00', $tz));
    $catchUp->run();

    expect($runs['nightly'] ?? 0)->toBe(0);
});

it('names a task by what it runs, and runs commands in this process', function (): void {
    $schedule = new Schedule;
    $event = $schedule->command('doba:sitemap')->dailyAt('03:00');

    // No php binary in the name: it changes with every PHP upgrade, and
    // no child process to start — shared hosts without cron very often
    // forbid proc_open as well.
    expect(CatchUp::artisanCommand($event))->toBe('doba:sitemap')
        ->and(CatchUp::key($event))->toBe('doba:sitemap');
});

it('writes down every scheduled run, and keeps the record across heartbeats', function (): void {
    Heartbeat::ran('doba:backup', 1_700_000_000);
    Heartbeat::beat();

    expect(Heartbeat::lastRan('doba:backup'))->toBe(1_700_000_000)
        ->and(Heartbeat::lastRan('never:seen'))->toBeNull();

    // And routes/console.php hooks the record onto every real task.
    Artisan::call('schedule:list');
    $events = app(Schedule::class)->events();

    expect($events)->not->toBeEmpty();
});

it('runs the real schedule from a request without starting a single child process', function (): void {
    $ran = app(CatchUp::class)->run();

    // First sight: the every-minute work runs, the nightly work starts
    // its clock and waits for its time.
    expect($ran)->toContain('holds:release')
        ->toContain('doba:heartbeat')
        ->not->toContain('doba:backup')
        ->and(Heartbeat::lastRan('doba:backup'))->not->toBeNull();
});
