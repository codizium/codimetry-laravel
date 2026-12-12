<?php

namespace Codizium\Codimetry\Console;

use Codizium\Codimetry\Client;
use Codizium\Codimetry\Scheduling\ScheduleInspector;
use Illuminate\Console\Command;
use Throwable;

/**
 * Registers every scheduled task as a check-in, with its cron expression, so Codimetry knows when
 * each run is due. Tasks removed from the schedule are removed from Codimetry. Run it on deploy.
 */
class SyncScheduleCommand extends Command
{
    protected $signature = 'codimetry:sync-schedule {--dry-run : Show what would be synced}';

    protected $description = 'Register scheduled tasks as Codimetry check-ins';

    public function handle(ScheduleInspector $inspector, Client $client): int
    {
        ['tasks' => $tasks, 'skipped' => $skipped] = $inspector->tasks();

        $this->table(['Check-in', 'Task', 'Schedule', 'Timezone'], array_map(fn ($t) => [$t['slug'], $t['name'], $t['schedule'], $t['timezone']], $tasks));
        foreach ($skipped as $s) {
            $this->components->warn("Skipped: {$s}");
        }
        if ($this->option('dry-run')) {
            return self::SUCCESS;
        }
        if (! $client->enabled()) {
            $this->components->warn('Codimetry is not configured (CODIMETRY_URL and CODIMETRY_KEY). Nothing sent.');

            return self::SUCCESS;
        }

        try {
            $response = $client->syncSchedule($tasks);
        } catch (Throwable $e) {
            $this->components->error("Could not reach Codimetry: {$e->getMessage()}");

            return self::FAILURE;
        }
        if ($response->failed()) {
            $errors = collect($response->json('errors', []))->flatten()->implode(' ');
            $this->components->error("Codimetry rejected the schedule: HTTP {$response->status()} ".($errors ?: $response->json('detail', '')));

            return self::FAILURE;
        }
        $this->components->info(sprintf('Schedule synced: %d created, %d updated, %d removed.', $response->json('created', 0), $response->json('updated', 0), $response->json('removed', 0)));

        return self::SUCCESS;
    }
}
