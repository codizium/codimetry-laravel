<?php

namespace Codizium\Codimetry\Health\Checks;

use Codizium\Codimetry\Health\Check;
use Codizium\Codimetry\Health\Result;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\DatabaseManager;
use Illuminate\Queue\QueueManager;
use Throwable;

/**
 * Backlog across the configured queues, how long the oldest job has waited (where the driver can
 * tell), and failed jobs in the last hour (database failed-job drivers). Skipped for `sync`.
 */
class QueueCheck implements Check
{
    /** @param  array<string, mixed>  $options */
    public function __construct(private QueueManager $queue, private Config $config, private DatabaseManager $db, private array $options = []) {}

    public function run(): ?Result
    {
        $connection = $this->options['connection'] ?? $this->config->get('queue.default');
        if ($this->config->get("queue.connections.{$connection}.driver") === 'sync') {
            return null;
        }

        try {
            $queue = $this->queue->connection($connection);
            $backlog = 0;
            $oldest = null;
            foreach ($this->options['queues'] ?? ['default'] as $name) {
                $backlog += $queue->size($name);
                if (method_exists($queue, 'creationTimeOfOldestPendingJob') && ($created = $queue->creationTimeOfOldestPendingJob($name))) {
                    $oldest = max($oldest ?? 0, time() - (int) $created);
                }
            }
        } catch (Throwable $e) {
            return Result::failing(class_basename($e).': '.$e->getMessage());
        }

        $data = ['backlog' => $backlog, 'oldest_job_age_s' => $oldest, 'failed_last_hour' => $this->failedLastHour()];
        $problems = array_filter([
            $backlog > ($this->options['backlog_degraded'] ?? 1000) ? "{$backlog} jobs waiting" : null,
            $oldest !== null && $oldest > ($this->options['oldest_job_degraded'] ?? 600) ? "oldest job waiting {$oldest}s" : null,
            ($data['failed_last_hour'] ?? 0) > ($this->options['failed_last_hour_degraded'] ?? 10) ? "{$data['failed_last_hour']} jobs failed in the last hour" : null,
        ]);

        return $problems ? Result::degraded(ucfirst(implode(', ', $problems)), $data) : Result::ok($data);
    }

    private function failedLastHour(): ?int
    {
        $failed = $this->config->get('queue.failed', []);
        if (! in_array($failed['driver'] ?? null, ['database', 'database-uuids'], true)) {
            return null;
        }
        try {
            return $this->db->connection($failed['database'] ?? null)->table($failed['table'] ?? 'failed_jobs')
                ->where('failed_at', '>=', now()->subHour())->count();
        } catch (Throwable) {
            return null;
        }
    }
}
