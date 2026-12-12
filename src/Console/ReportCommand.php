<?php

namespace Codizium\Codimetry\Console;

use Codizium\Codimetry\Codimetry;
use Illuminate\Console\Command;
use Throwable;

class ReportCommand extends Command
{
    protected $signature = 'codimetry:report {--dry-run : Run the checks and print the report without sending it}';

    protected $description = 'Run health checks and send the report to Codimetry';

    public function handle(Codimetry $codimetry): int
    {
        $report = $codimetry->report();

        if ($this->option('dry-run') || $this->output->isVerbose()) {
            $this->table(['Component', 'Status', 'Details'], collect($report['components'])->map(fn ($c, $name) => [
                $name, $c['status'], collect($c)->except('status')->map(fn ($v, $k) => "{$k}: {$v}")->implode(', '),
            ])->values()->all());
        }
        if ($this->option('dry-run')) {
            return self::SUCCESS;
        }
        if (! $codimetry->client()->enabled()) {
            $this->components->warn('Codimetry is not configured (CODIMETRY_URL and CODIMETRY_KEY). Nothing sent.');

            return self::SUCCESS;
        }

        try {
            $response = $codimetry->sendReport($report);
        } catch (Throwable $e) {
            $this->components->error("Could not reach Codimetry: {$e->getMessage()}");

            return self::FAILURE;
        }
        if ($response->failed()) {
            $this->components->error("Codimetry rejected the report: HTTP {$response->status()} ".($response->json('detail') ?? $response->json('title') ?? ''));

            return self::FAILURE;
        }
        $this->components->info('Health report sent. Status: '.$response->json('status'));

        return self::SUCCESS;
    }
}
