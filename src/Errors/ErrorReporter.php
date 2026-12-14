<?php

namespace Codizium\Codimetry\Errors;

use Codizium\Codimetry\Client;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends exceptions Laravel reports to Codimetry (POST /api/v1/errors). Hooked into the exception
 * handler, so whatever Laravel would not report (validation, 404, auth) is not sent either.
 *
 * Web requests send after the response has gone out; console commands and queue workers send at
 * once. Sending never throws and never retries: an error report must not cause another error.
 * Request bodies, cookies and local variables are never collected; Codimetry scrubs credentials
 * from the rest before storing it.
 */
class ErrorReporter
{
    /** Most reports per web request or queue job. */
    private const MAX_PER_PROCESS_WINDOW = 20;

    private const CONTEXT_LINES = 5;

    private const HEADER_ALLOW = ['user-agent', 'referer', 'accept', 'accept-language', 'content-type', 'host', 'x-request-id'];

    /** @var list<array<string, mixed>> */
    private array $pending = [];

    /** @var array<string, true> */
    private array $seen = [];

    private int $sent = 0;

    private bool $reporting = false;

    private bool $flushRegistered = false;

    /** @param  array<string, mixed>  $config  the `codimetry-sdk` config */
    public function __construct(private Container $app, private Client $client, private array $config) {}

    public function enabled(): bool
    {
        return $this->client->enabled() && (bool) ($this->config['errors']['enabled'] ?? true);
    }

    public function report(Throwable $e): void
    {
        if ($this->reporting || ! $this->enabled() || $this->ignored($e) || $this->handlingAReport()) {
            return;
        }
        $this->reporting = true;
        try {
            // The same exception from the same place once per request or job; a hard cap per process.
            $key = get_class($e).'@'.$e->getFile().':'.$e->getLine();
            if (isset($this->seen[$key]) || $this->sent + count($this->pending) >= self::MAX_PER_PROCESS_WINDOW) {
                return;
            }
            $this->seen[$key] = true;
            $sample = (float) ($this->config['errors']['sample_rate'] ?? 1.0);
            if ($sample < 1.0 && mt_rand() / mt_getrandmax() > $sample) {
                return;
            }

            $this->pending[] = $this->event($e);
            if ($this->app->runningInConsole()) {
                $this->flush();
            } elseif (! $this->flushRegistered && method_exists($this->app, 'terminating')) {
                $this->flushRegistered = true;
                $this->app->terminating(fn () => $this->flush());
            }
        } catch (Throwable) {
            // Never let reporting break the app.
        } finally {
            $this->reporting = false;
        }
    }

    public function flush(): void
    {
        $events = $this->pending;
        $this->pending = [];
        foreach ($events as $event) {
            try {
                $this->client->error($event);
                $this->sent++;
            } catch (Throwable) {
                // Unreachable Codimetry: drop it; the app's own log still has the exception.
            }
        }
        if (! $this->app->runningInConsole()) {
            // End of a web request: the next request (Octane keeps the process) starts afresh.
            // Queue workers reset per job instead (see reset()).
            $this->reset();
            $this->flushRegistered = false;
        }
    }

    /** Called between queue jobs so the cap applies per job, not per worker lifetime. */
    public function reset(): void
    {
        $this->seen = [];
        $this->sent = 0;
    }

    /** @return array<string, mixed> a Codimetry error event (POST /api/v1/errors) */
    public function event(Throwable $e): array
    {
        $chain = [];
        for ($x = $e; $x !== null && count($chain) < 10; $x = $x->getPrevious()) {
            $chain[] = $x;
        }

        $event = [
            'event_id' => (string) Str::uuid(),
            'timestamp' => microtime(true),
            'level' => 'error',
            'release' => $this->config['app_version'] ?? null ?: (config('app.version') ?: null),
            'server' => gethostname() ?: null,
            // The exception that was thrown first, then what caused it.
            'exceptions' => array_map(fn (Throwable $t) => $this->exception($t, $t === $e), $chain),
            'context' => [
                'runtime' => ['name' => 'php', 'version' => PHP_VERSION],
                'os' => ['name' => PHP_OS_FAMILY],
                'laravel' => ['version' => $this->app->version()],
            ],
            'tags' => [],
            'sdk' => 'codimetry-laravel/'.Client::VERSION,
        ];

        if ($this->app->runningInConsole()) {
            $argv = $_SERVER['argv'] ?? [];
            $event['transaction'] = 'artisan '.implode(' ', array_slice(is_array($argv) ? $argv : [], 1, 2));
        } elseif ($this->app->bound('request')) {
            $this->addRequest($event);
        }

        return $event;
    }

    /** @return array<string, mixed> */
    private function exception(Throwable $t, bool $outermost): array
    {
        $frames = [];
        // getTrace() is newest call first and excludes the throw site; rebuild oldest first.
        $trace = $t->getTrace();
        $calls = array_reverse($trace);
        foreach ($calls as $i => $call) {
            // A trace entry's file:line is where its function was called from, so that line sits
            // inside the caller's function: the entry before it, once reversed ({main} for the first).
            $frames[] = $this->frame($call['file'] ?? null, $call['line'] ?? null, isset($calls[$i - 1]) ? $this->fn($calls[$i - 1]) : null);
        }
        $frames[] = $this->frame($t->getFile(), $t->getLine(), isset($trace[0]) ? $this->fn($trace[0]) : null);
        $frames = array_values(array_filter($frames, fn ($f) => $f['file'] !== null));

        return array_filter([
            'type' => get_class($t),
            'message' => Str::limit($t->getMessage(), 4000, ''),
            // Reached Laravel's exception handler: nothing in the app caught it.
            'handled' => $outermost ? false : null,
            'frames' => array_slice($frames, -60),   // outermost call first, the throw site last
        ], fn ($v) => $v !== null);
    }

    /** @param  array<string, mixed>  $call */
    private function fn(array $call): ?string
    {
        if (! isset($call['function'])) {
            return null;
        }

        return isset($call['class']) ? $call['class'].'::'.$call['function'] : $call['function'];
    }

    /** @return array<string, mixed> */
    private function frame(?string $file, ?int $line, ?string $function): array
    {
        $base = rtrim(base_path(), '/').'/';
        $inApp = $file !== null && str_starts_with($file, $base) && ! str_contains($file, '/vendor/');
        $frame = [
            'file' => $file !== null ? (str_starts_with($file, $base) ? substr($file, strlen($base)) : $file) : null,
            'line' => $line,
            'function' => $function,
            'in_app' => $inApp,
        ];
        if ($inApp && $line && is_readable($file) && filesize($file) < 2_000_000) {
            $lines = @file($file, FILE_IGNORE_NEW_LINES) ?: [];
            $idx = $line - 1;
            if (isset($lines[$idx])) {
                $frame['code'] = [
                    'before' => array_slice($lines, max(0, $idx - self::CONTEXT_LINES), min(self::CONTEXT_LINES, $idx)),
                    'line' => $lines[$idx],
                    'after' => array_slice($lines, $idx + 1, self::CONTEXT_LINES),
                ];
            }
        }

        return $frame;
    }

    /** @param  array<string, mixed>  $event */
    private function addRequest(array &$event): void
    {
        $request = $this->app->make('request');
        $headers = [];
        foreach ($request->headers->all() as $name => $values) {
            if (in_array(strtolower($name), self::HEADER_ALLOW, true)) {
                $headers[$name] = implode(', ', $values);
            }
        }
        $event['request'] = [
            'method' => $request->getMethod(),
            'url' => $request->url(),
            'query' => (string) $request->getQueryString(),
            'headers' => $headers,
        ];
        $route = $request->route();
        if (is_object($route) && method_exists($route, 'uri')) {
            $event['transaction'] = $request->getMethod().' /'.ltrim($route->uri(), '/');
            if ($name = $route->getName()) {
                $event['tags']['route'] = $name;
            }
        }
        try {
            $id = $this->app->bound('auth') ? $this->app->make('auth')->id() : null;
            if ($id !== null) {
                $event['user'] = ['id' => (string) $id];
            }
        } catch (Throwable) {
        }
    }

    /** True inside a request that is itself an error report (Codimetry monitoring itself): no loops. */
    private function handlingAReport(): bool
    {
        return ! $this->app->runningInConsole() && $this->app->bound('request')
            && $this->app->make('request')->headers->has(Client::REPORT_HEADER);
    }

    private function ignored(Throwable $e): bool
    {
        foreach ($this->config['errors']['ignore'] ?? [] as $class) {
            if ($e instanceof $class) {
                return true;
            }
        }

        return false;
    }
}
