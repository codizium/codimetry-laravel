# codimetry-laravel

Reports a Laravel application's health, scheduled tasks and deployments to [Codimetry](https://github.com/codizium/codimetry).

- **Health** every minute: database, cache, queue (backlog, oldest job, failures in the last hour), scheduler, optional SMTP, and any checks you add.
- **Scheduled tasks** become Codimetry check-ins automatically. Codimetry knows each cron expression, so it alerts when a run is late or fails.
- **Releases**: one command at the end of a deploy puts a marker in Codimetry.

Works on shared hosting (cPanel) too: all it needs is the scheduler's cron entry and outbound HTTPS.

## Install

```sh
composer require codizium/codimetry-laravel
```

In Codimetry, open the project, create an API key for the environment (scopes: `health`, `check-ins`, `check-ins:write`, `releases`), and add it to `.env`:

```dotenv
CODIMETRY_URL=https://codimetry.example.com
CODIMETRY_KEY=cmp_…
```

Each environment uses its own key; the key decides the project and environment. Without a key the package does nothing.

Then register your scheduled tasks (run this on every deploy):

```sh
php artisan codimetry:sync-schedule
```

That's it. The package adds `codimetry:report` to your schedule every minute, so make sure `php artisan schedule:run` runs every minute from cron.

## Custom checks

```php
use Codizium\Codimetry\Facades\Codimetry;
use Codizium\Codimetry\Health\Result;

// In a service provider's boot():
Codimetry::check('ext:paystack', fn () => Http::timeout(3)->get('https://api.paystack.co')->successful());

Codimetry::check('storage', function () {
    $free = disk_free_space(storage_path());
    return $free < 1_000_000_000
        ? Result::degraded('Less than 1 GB free', ['free_bytes' => (int) $free])
        : Result::ok(['free_bytes' => (int) $free]);
});
```

A check returns a `Result`, `true`/`false`, a status (`ok`, `degraded`, `failing`) or a string describing a failure. An exception counts as failing. Names match `[a-z0-9_:-]{1,64}`. Codimetry removes anything that looks like a credential from details before storing them.

Preview what will be sent:

```sh
php artisan codimetry:report --dry-run
```

## Scheduled tasks

Each task's check-in slug comes from its name, or from its artisan command: `reports:send --daily` becomes `reports-send-daily`. Unnamed closures are skipped, so give them `->name('…')`.

```php
Schedule::command('reports:send')->dailyAt('02:00')->codimetry('nightly-reports', grace: 900);
Schedule::command('cache:prune-stale-tags')->hourly()->withoutCodimetry();
```

Start, success and failure (with exit code or exception) are pinged automatically. For work outside the scheduler:

```php
Codimetry::monitor('import-orders', fn () => $importer->run());
```

## Releases

```sh
php artisan codimetry:release                # version from `git describe`, commit from CI or git
php artisan codimetry:release 2.14.0 --notes="Faster checkout"
```

Reporting the same version twice is safe.

## Configuration

`php artisan vendor:publish --tag=codimetry-config` publishes `config/codimetry-sdk.php`: queue names and thresholds, which checks run, the default grace period and tasks to exclude.

Monitoring never breaks your app: pings and reports run from the scheduler with short timeouts, and failures are only logged.

## Requirements

PHP 8.2+, Laravel 11 or 12.
