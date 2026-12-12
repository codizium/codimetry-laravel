<?php

namespace Codizium\Codimetry\Console;

use Codizium\Codimetry\Client;
use Illuminate\Console\Command;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Records a deployment. Run it at the end of a deploy. Without arguments it uses the current git
 * tag (or commit) as the version, and CI variables for the commit and who deployed.
 */
class ReleaseCommand extends Command
{
    protected $signature = 'codimetry:release
        {release? : Version, for example 2.14.0 (default: git describe)}
        {--commit= : Commit SHA (default: CI variable or git HEAD)}
        {--by= : Who or what deployed (default: CI name or the current user)}
        {--notes= : Free-text release notes}';

    protected $description = 'Record a deployment in Codimetry';

    public function handle(Client $client): int
    {
        $version = $this->argument('release') ?: $this->git('describe', '--tags', '--always');
        if (! $version) {
            $this->components->error('No version given and none could be read from git.');

            return self::FAILURE;
        }
        $release = [
            'version' => $version,
            'commit_sha' => $this->option('commit') ?: (env('GITHUB_SHA') ?: env('CI_COMMIT_SHA') ?: $this->git('rev-parse', 'HEAD')),
            'deployed_by' => $this->option('by') ?: (env('GITHUB_ACTOR') ? 'github-actions ('.env('GITHUB_ACTOR').')' : (env('GITLAB_USER_LOGIN') ?: get_current_user())),
            'deployed_at' => now()->toIso8601String(),
            'notes' => $this->option('notes'),
        ];
        if (! $client->enabled()) {
            $this->components->warn('Codimetry is not configured (CODIMETRY_URL and CODIMETRY_KEY). Nothing sent.');

            return self::SUCCESS;
        }

        try {
            $response = $client->release($release);
        } catch (Throwable $e) {
            $this->components->error("Could not reach Codimetry: {$e->getMessage()}");

            return self::FAILURE;
        }
        if ($response->failed()) {
            $errors = collect($response->json('errors', []))->flatten()->implode(' ');
            $this->components->error("Codimetry rejected the release: HTTP {$response->status()} ".($errors ?: $response->json('detail', '')));

            return self::FAILURE;
        }
        $this->components->info($response->status() === 201
            ? "Release {$version} recorded for {$response->json('environment')}."
            : "Release {$version} was already recorded for {$response->json('environment')}.");

        return self::SUCCESS;
    }

    private function git(string ...$args): ?string
    {
        try {
            $process = new Process(['git', ...$args], base_path());
            $process->run();

            return $process->isSuccessful() ? (trim($process->getOutput()) ?: null) : null;
        } catch (Throwable) {
            return null;
        }
    }
}
