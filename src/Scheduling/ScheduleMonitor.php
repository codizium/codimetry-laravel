<?php

namespace Codizium\Codimetry\Scheduling;

use Codizium\Codimetry\Client;
use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Str;
use Psr\Log\LoggerInterface;
use Throwable;
use WeakMap;

/**
 * Turns scheduled tasks into Codimetry check-ins. The same slug is used when syncing the schedule
 * (codimetry:sync-schedule) and when pinging, so a task maps to one check-in.
 *
 * Slug: the task's name (->name() / ->description()) or its artisan command, lower-cased, with
 * anything other than letters and digits turned into dashes. Override with ->codimetry('slug').
 */
class ScheduleMonitor
{
    public const LAST_RUN_KEY = 'codimetry:scheduler:last_run';

    /** Never a check-in: it is what reports the scheduler is alive. */
    public const REPORT_COMMAND = 'codimetry:report';

    /** @var WeakMap<Event, array{slug: ?string, grace: ?int, skip: bool}> */
    private WeakMap $overrides;

    /** @param  array<string, mixed>  $options */
    public function __construct(private Client $client, private Cache $cache, private LoggerInterface $log, private array $options = [])
    {
        $this->overrides = new WeakMap;
    }

    public function override(Event $event, ?string $slug = null, ?int $grace = null, bool $skip = false): void
    {
        $this->overrides[$event] = ['slug' => $slug, 'grace' => $grace, 'skip' => $skip];
    }

    public function slugFor(Event $event): ?string
    {
        if ($this->overrides[$event]['skip'] ?? false) {
            return null;
        }
        $name = $this->nameFor($event);
        if ($name === null || str_starts_with($name, self::REPORT_COMMAND)) {
            return null;
        }
        $slug = $this->overrides[$event]['slug'] ?? null;
        $slug ??= Str::limit(Str::slug(preg_replace('/[^A-Za-z0-9]+/', ' ', $name) ?? ''), 64, '');
        $slug = trim(strtolower($slug), '-');
        if ($slug === '' || in_array($slug, $this->options['exclude'] ?? [], true) || in_array($name, $this->options['exclude'] ?? [], true)) {
            return null;
        }

        return $slug;
    }

    public function graceFor(Event $event): ?int
    {
        return $this->overrides[$event]['grace'] ?? $this->options['grace_seconds'] ?? null;
    }

    /** The task's name, or the artisan command without the PHP binary and artisan path. */
    public function nameFor(Event $event): ?string
    {
        if (filled($event->description)) {
            return trim($event->description);
        }
        if (blank($event->command)) {
            return null; // An unnamed closure: nothing stable to identify it by.
        }

        return trim(preg_replace("/^.*?['\"]?artisan['\"]?\s+/", '', $event->command) ?? $event->command);
    }

    public function lastRunAt(): ?int
    {
        $value = $this->cache->get(self::LAST_RUN_KEY);

        return is_numeric($value) ? (int) $value : null;
    }

    public function starting(ScheduledTaskStarting $e): void
    {
        $this->remember(fn () => $this->cache->forever(self::LAST_RUN_KEY, time()));
        $this->ping($e->task, 'start');
    }

    public function finished(ScheduledTaskFinished $e): void
    {
        // A background task has only been launched here; ScheduledBackgroundTaskFinished reports it.
        if ($e->task->runInBackground) {
            return;
        }
        $this->ping($e->task, $e->task->exitCode ? 'fail' : 'success', (int) round($e->runtime * 1000), $e->task->exitCode ? "Exit code {$e->task->exitCode}" : null);
    }

    public function backgroundFinished(ScheduledBackgroundTaskFinished $e): void
    {
        $this->ping($e->task, $e->task->exitCode ? 'fail' : 'success', null, $e->task->exitCode ? "Exit code {$e->task->exitCode}" : null);
    }

    public function failed(ScheduledTaskFailed $e): void
    {
        $this->ping($e->task, 'fail', null, class_basename($e->exception).': '.$e->exception->getMessage());
    }

    private function ping(Event $task, string $state, ?int $durationMs = null, ?string $message = null): void
    {
        if (! ($this->options['monitor'] ?? true) || ! $this->client->enabled() || ! ($slug = $this->slugFor($task))) {
            return;
        }
        // Never let monitoring break the schedule.
        try {
            $response = $this->client->checkIn($slug, $state, $durationMs, $message);
            if ($response->status() === 404) {
                $this->log->debug("Codimetry has no check-in '{$slug}'. Run php artisan codimetry:sync-schedule.");
            } elseif ($response->failed()) {
                $this->log->warning("Codimetry check-in '{$slug}' ({$state}) returned HTTP {$response->status()}.");
            }
        } catch (Throwable $e) {
            $this->log->warning("Codimetry check-in '{$slug}' ({$state}) failed: {$e->getMessage()}");
        }
    }

    private function remember(callable $fn): void
    {
        try {
            $fn();
        } catch (Throwable) {
            // The cache being down is reported by the cache check, not here.
        }
    }
}
