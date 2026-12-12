<?php

namespace Codizium\Codimetry;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;

/**
 * Thin HTTP client for the Codimetry SDK API (/api/v1). One Idempotency-Key per call, reused by
 * its retries, so a retried POST is never recorded twice.
 */
class Client
{
    public const VERSION = '0.1.0';

    public function __construct(private Factory $http, private array $config) {}

    public function enabled(): bool
    {
        return (bool) ($this->config['enabled'] ?? true) && filled($this->config['url'] ?? null) && filled($this->config['key'] ?? null);
    }

    /** @param  array<string, mixed>  $report */
    public function health(array $report): Response
    {
        return $this->request()->post('health', $report);
    }

    /** @param  'start'|'success'|'fail'  $state */
    public function checkIn(string $slug, string $state = 'success', ?int $durationMs = null, ?string $message = null): Response
    {
        $body = array_filter(['duration_ms' => $durationMs, 'message' => $message !== null ? Str::limit($message, 1990) : null], fn ($v) => $v !== null);

        // Check-in pings run inside the scheduler: one short attempt, never a retry loop.
        return $this->request(retries: 0)->post('check-ins/'.rawurlencode($slug).'?state='.$state, $body ?: (object) []);
    }

    /** @param  list<array<string, mixed>>  $tasks */
    public function syncSchedule(array $tasks): Response
    {
        return $this->request()->put('check-ins', ['tasks' => $tasks]);
    }

    /** @param  array<string, mixed>  $release */
    public function release(array $release): Response
    {
        return $this->request()->post('releases', array_filter($release, fn ($v) => $v !== null && $v !== ''));
    }

    private function request(int $retries = 2): PendingRequest
    {
        $timeout = (float) ($this->config['timeout'] ?? 5);

        return $this->http
            ->baseUrl(rtrim((string) $this->config['url'], '/').'/api/v1')
            ->withToken((string) $this->config['key'])
            ->acceptJson()
            ->asJson()
            ->withUserAgent('codimetry-laravel/'.self::VERSION)
            ->withHeaders(['Idempotency-Key' => (string) Str::ulid()])
            ->timeout((int) max(1, ceil($timeout)))
            ->connectTimeout((int) max(1, min(3, ceil($timeout))))
            // Retry only what may succeed later: connection errors, 429 and 5xx.
            ->retry($retries + 1, fn (int $attempt) => 250 * $attempt, function ($e) {
                return $e instanceof ConnectionException
                    || ($e->response ?? null)?->status() === 429
                    || (($e->response ?? null)?->serverError() ?? false);
            }, throw: false);
    }
}
