<?php

namespace Codizium\Codimetry;

use Closure;
use Codizium\Codimetry\Health\Check;
use Codizium\Codimetry\Health\Checks\CacheCheck;
use Codizium\Codimetry\Health\Checks\DatabaseCheck;
use Codizium\Codimetry\Health\Checks\MailCheck;
use Codizium\Codimetry\Health\Checks\QueueCheck;
use Codizium\Codimetry\Health\Checks\SchedulerCheck;
use Codizium\Codimetry\Health\Result;
use Codizium\Codimetry\Scheduling\ScheduleMonitor;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Client\Response;
use InvalidArgumentException;
use Throwable;

/**
 * Entry point (facade `Codimetry`): register custom checks, build and send health reports, ping
 * check-ins and record releases.
 *
 *   Codimetry::check('ext:paystack', fn () => Http::timeout(3)->get('https://api.paystack.co')->successful());
 */
class Codimetry
{
    /** @var array<string, Closure|Check> */
    private array $checks = [];

    /** @param  array<string, mixed>  $config */
    public function __construct(private Container $app, private Client $client, private array $config) {}

    public function client(): Client
    {
        return $this->client;
    }

    /**
     * Add a component to every health report. The callback returns a Result, true/false, a status
     * string (ok, degraded, failing), or a string describing a failure. Exceptions count as failing.
     */
    public function check(string $name, Closure|Check $check): static
    {
        if (! preg_match('/^[a-z0-9_:\-]{1,64}$/', $name)) {
            throw new InvalidArgumentException("Codimetry component names must match [a-z0-9_:-]{1,64}; got '{$name}'.");
        }
        $this->checks[$name] = $check;

        return $this;
    }

    /** @return array<string, Closure|Check> built-in checks that are enabled, then custom ones */
    public function checks(): array
    {
        $c = $this->config['health']['checks'] ?? [];
        $on = fn (string $k) => (bool) ($c[$k]['enabled'] ?? false);
        $checks = [];

        if ($on('database')) {
            foreach ($c['database']['connections'] ?? [null] as $connection) {
                $checks[$connection ? "database:{$connection}" : 'database'] = new DatabaseCheck($this->app->make('db'), $connection);
            }
        }
        if ($on('cache')) {
            $checks['cache'] = new CacheCheck($this->app->make('cache'), $c['cache']['store'] ?? null);
        }
        if ($on('queue')) {
            $checks['queue'] = new QueueCheck($this->app->make('queue'), $this->app->make('config'), $this->app->make('db'), $c['queue']);
        }
        if ($on('scheduler')) {
            $checks['scheduler'] = new SchedulerCheck($this->app->make(ScheduleMonitor::class), (int) ($c['scheduler']['stale_after'] ?? 180));
        }
        if ($on('mail')) {
            $checks['mail'] = new MailCheck($this->app->make('config'));
        }

        return [...$checks, ...$this->checks];
    }

    /**
     * Run every check. The overall status is left for Codimetry to derive (worst component).
     *
     * @return array{status?: string, app_version: ?string, reported_at: string, components: array<string, array<string, mixed>>}
     */
    public function report(): array
    {
        $components = [];
        foreach ($this->checks() as $name => $check) {
            $start = hrtime(true);
            try {
                $result = $check instanceof Check ? $check->run() : Result::from($this->app->call($check));
            } catch (Throwable $e) {
                $result = Result::failing(class_basename($e).': '.$e->getMessage());
            }
            if ($result === null) {
                continue;
            }
            if (! array_key_exists('latency_ms', $result->data) && ! $check instanceof Check) {
                $result = $result->with(['latency_ms' => (int) round((hrtime(true) - $start) / 1e6)]);
            }
            $components[$name] = $result->toArray();
        }

        $report = [
            'app_version' => $this->config['app_version'] ?? $this->app->make('config')->get('app.version'),
            'reported_at' => now()->toIso8601String(),
            'components' => $components,
        ];
        // With no components there is nothing to derive from: say the app itself is up.
        if ($components === []) {
            $report['status'] = 'ok';
        }

        return $report;
    }

    public function sendReport(?array $report = null): Response
    {
        return $this->client->health($report ?? $this->report());
    }

    /** Ping a check-in by slug, for work that does not run from the scheduler. */
    public function checkIn(string $slug, string $state = 'success', ?int $durationMs = null, ?string $message = null): Response
    {
        return $this->client->checkIn($slug, $state, $durationMs, $message);
    }

    /**
     * Wrap a job in start/success/fail pings, timing it.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function monitor(string $slug, Closure $work): mixed
    {
        $quiet = function (Closure $fn) {
            try {
                $this->client->enabled() && $fn();
            } catch (Throwable) {
                // Monitoring must never break the work it watches.
            }
        };
        $quiet(fn () => $this->client->checkIn($slug, 'start'));
        $start = hrtime(true);
        try {
            $result = $work();
        } catch (Throwable $e) {
            $quiet(fn () => $this->client->checkIn($slug, 'fail', (int) round((hrtime(true) - $start) / 1e6), class_basename($e).': '.$e->getMessage()));

            throw $e;
        }
        $quiet(fn () => $this->client->checkIn($slug, 'success', (int) round((hrtime(true) - $start) / 1e6)));

        return $result;
    }

    /** @param  array{version:string,commit_sha?:?string,deployed_by?:?string,deployed_at?:?string,notes?:?string}  $release */
    public function release(array $release): Response
    {
        return $this->client->release($release);
    }
}
