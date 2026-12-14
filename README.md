# codimetry-laravel

Reports a Laravel application's health, scheduled tasks and deployments to [Codimetry](https://github.com/codizium/codimetry).

- **Health** every minute: database, cache, queue (backlog, oldest job, failures in the last hour), scheduler, optional SMTP, and any checks you add.
- **Scheduled tasks** become Codimetry check-ins automatically. Codimetry knows each cron expression, so it alerts when a run is late or fails.
- **Releases**: one command at the end of a deploy puts a marker in Codimetry.
- **Errors**: every exception Laravel reports is sent to Codimetry, grouped into issues with the stack trace, the code around each frame and the release it happened in.
- **Logs**: add the `codimetry` channel to your log stack and your log lines become searchable in Codimetry next to the server's own logs.

Works on shared hosting (cPanel) too: all it needs is the scheduler's cron entry and outbound HTTPS.

## Install

```sh
composer require codizium/codimetry-laravel
```

In Codimetry, open the project, create an API key for the environment (scopes: `health`, `check-ins`, `check-ins:write`, `releases`, `errors`, `logs`), and add it to `.env`:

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

## Errors

With a key that has the `errors` scope, exceptions are reported automatically through Laravel's exception handler. Anything Laravel doesn't report, such as validation errors, 404s and authentication failures, isn't sent either. `$this->reportable()` and `dontReport` rules in your app apply first.

- **Web requests** send after the response has gone out, so users don't wait. Console commands and queue jobs send at once.
- **Failures are harmless:** a report never throws and never retries. If Codimetry is unreachable, the exception is still in your own log.
- **Rate cap:** the same exception from the same place is sent once per request or job, and at most 20 errors per request or job.
- **Privacy:** request bodies, cookies and local variables are never collected. Codimetry also removes credentials and personal data (emails, IP addresses) before storing anything.

```dotenv
CODIMETRY_ERRORS=false              # switch it off
CODIMETRY_ERRORS_SAMPLE_RATE=0.25   # send a quarter, for very noisy apps
```

To skip exception classes, publish the config and list them under `errors.ignore`.

## Logs

With a key that has the `logs` scope, add the `codimetry` channel to your stack. Nothing else is needed: the package defines the channel for you.

```dotenv
LOG_STACK=single,codimetry
CODIMETRY_LOG_LEVEL=info   # optional; the default sends everything (debug and up)
```

- **Batched:** lines are sent 100 at a time, and whatever is left when a request, job or command ends. Web requests send after the response has gone out.
- **Failures are harmless:** sending never throws, never retries and never logs about itself. Your `single` channel still has every line.
- **What is sent:** the message, level, channel, context (exceptions as one line of text) and the host name. Codimetry masks passwords, tokens and keys before storing anything, and keeps logs for 14 days.

If your app runs on a server with the Codimetry agent, you can ship `storage/logs/*.log` from there instead (Servers → Log sources), and skip the channel.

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
