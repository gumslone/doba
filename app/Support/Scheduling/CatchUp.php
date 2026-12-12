<?php

declare(strict_types=1);

namespace App\Support\Scheduling;

use Carbon\CarbonImmutable;
use Cron\CronExpression;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The schedule, run from a visitor's request on a host with no cron (§15).
 *
 * `schedule:run` asks one question — "what is due in THIS minute?" — which
 * is the right question for something that runs every minute and the
 * wrong one for something that runs when a visitor happens by. Asked from
 * a page view at 14:07, the 03:15 backup is not due, and never will be:
 * on a cron-less host the nightly jobs ran only if somebody loaded a page
 * in exactly the right minute, which at three in the morning is nobody.
 * No backups, no availability beyond the first year, no guest mail, no
 * retention run — while the health page said the scheduler worked.
 *
 * So this asks the other question: "what has come due since it last
 * ran?" Each task's last run is written down, and a task whose scheduled
 * time has passed since then runs now. The nightly backup happens at the
 * first visit after 03:15 instead of never.
 *
 * Commands run in this process rather than as child processes: shared
 * hosts that offer no cron very often forbid proc_open too.
 */
class CatchUp
{
    public function __construct(protected Application $app) {}

    /**
     * Run everything that has come due. Returns what ran.
     *
     * @return array<int,string>
     */
    public function run(?CarbonImmutable $now = null): array
    {
        // The schedule lives in routes/console.php, which only the console
        // kernel reads.
        $this->app->make(Kernel::class)->bootstrap();

        $now ??= CarbonImmutable::now();
        $ran = [];

        foreach ($this->app->make(Schedule::class)->events() as $event) {
            $key = self::key($event);

            try {
                if (! $event->filtersPass($this->app) || ! $this->isDue($event, $key, $now)) {
                    continue;
                }

                $this->execute($event);
                Heartbeat::ran($key, $now->getTimestamp());
                $ran[] = $key;
            } catch (Throwable $e) {
                // One task that fails must not stop the ones after it; and
                // it is left unrecorded, so the next visit tries again.
                Log::warning("Scheduled task [{$key}] failed when run from a visitor's request: ".$e->getMessage());
            }
        }

        return $ran;
    }

    /**
     * Has this task's time come since it last ran?
     */
    protected function isDue(Event $event, string $key, CarbonImmutable $now): bool
    {
        $timezone = $event->timezone ?: (string) config('app.timezone');
        $local = $now->setTimezone($timezone);

        // The most recent moment the schedule says it should have run.
        $scheduled = (new CronExpression($event->expression))
            ->getPreviousRunDate($local->toDateTimeString(), 0, true, (string) $timezone)
            ->getTimestamp();

        $last = Heartbeat::lastRan($key);

        if ($last === null) {
            // Never seen: start the clock now rather than run the whole
            // night's work at once on the first page view after install.
            // It runs when its next time comes.
            Heartbeat::ran($key, $now->getTimestamp());

            return $event->isDue($this->app);
        }

        return $last < $scheduled;
    }

    protected function execute(Event $event): void
    {
        $artisan = $event instanceof CallbackEvent ? null : self::artisanCommand($event);

        if ($artisan === null) {
            $event->run($this->app);   // a closure, or something not ours to parse

            return;
        }

        @set_time_limit(300);

        Artisan::call($artisan);
    }

    /**
     * The stable name of a task: what it runs, not which PHP binary
     * would have run it.
     */
    public static function key(Event $event): string
    {
        if ($event instanceof CallbackEvent) {
            return (string) ($event->description ?: $event->mutexName());
        }

        return self::artisanCommand($event) ?? $event->mutexName();
    }

    /**
     * "holds:release" out of "'/usr/bin/php' 'artisan' holds:release".
     */
    public static function artisanCommand(Event $event): ?string
    {
        if (preg_match('/[\'"]?artisan[\'"]?\s+(.+)$/', (string) $event->command, $m) !== 1) {
            return null;
        }

        return trim($m[1]);
    }
}
