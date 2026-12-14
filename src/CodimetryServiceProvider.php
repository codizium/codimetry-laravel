<?php

namespace Codizium\Codimetry;

use Codizium\Codimetry\Console\ReleaseCommand;
use Codizium\Codimetry\Console\ReportCommand;
use Codizium\Codimetry\Console\SyncScheduleCommand;
use Codizium\Codimetry\Errors\ErrorReporter;
use Codizium\Codimetry\Logs\LogHandler;
use Codizium\Codimetry\Scheduling\ScheduleInspector;
use Codizium\Codimetry\Scheduling\ScheduleMonitor;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Client\Factory;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event as Events;
use Illuminate\Support\ServiceProvider;
use Monolog\Logger;
use Throwable;

class CodimetryServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/codimetry-sdk.php', 'codimetry-sdk');

        $this->app->singleton(Client::class, fn (Application $app) => new Client($app->make(Factory::class), $app['config']['codimetry-sdk']));
        $this->app->singleton(Codimetry::class, fn (Application $app) => new Codimetry($app, $app->make(Client::class), $app['config']['codimetry-sdk']));
        $this->app->singleton(ScheduleMonitor::class, fn (Application $app) => new ScheduleMonitor(
            $app->make(Client::class), $app->make('cache.store'), $app->make('log'), $app['config']['codimetry-sdk.schedule'] ?? [],
        ));
        $this->app->singleton(ErrorReporter::class, fn (Application $app) => new ErrorReporter($app, $app->make(Client::class), $app['config']['codimetry-sdk']));
        $this->app->singleton(LogHandler::class, fn (Application $app) => new LogHandler(
            $app, $app->make(Client::class),
            batch: max(1, (int) ($app['config']['codimetry-sdk.logs.batch'] ?? 100)),
            level: $app['config']['codimetry-sdk.logs.level'] ?? 'debug',
        ));
        // A ready-made `codimetry` channel, so LOG_STACK=single,codimetry works without editing logging.php.
        if (! $this->app['config']->has('logging.channels.codimetry')) {
            $this->app['config']->set('logging.channels.codimetry', ['driver' => 'codimetry']);
        }
        $this->app->bind(ScheduleInspector::class, fn (Application $app) => new ScheduleInspector(
            $app->make(Schedule::class), $app->make(ScheduleMonitor::class), (string) $app['config']['app.timezone'],
        ));
    }

    public function boot(): void
    {
        $this->publishes([__DIR__.'/../config/codimetry-sdk.php' => config_path('codimetry-sdk.php')], 'codimetry-config');

        // ->codimetry('custom-slug', grace: 600) and ->withoutCodimetry() on scheduled tasks.
        Event::macro('codimetry', function (?string $slug = null, ?int $grace = null) {
            /** @var Event $this */
            app(ScheduleMonitor::class)->override($this, $slug, $grace);

            return $this;
        });
        Event::macro('withoutCodimetry', function () {
            /** @var Event $this */
            app(ScheduleMonitor::class)->override($this, skip: true);

            return $this;
        });

        $this->app->make('log')->extend('codimetry', function (Application $app, array $config) {
            $handler = $app->make(LogHandler::class);
            if (isset($config['level'])) {
                $handler->setLevel($config['level']);
            }

            // Named like Laravel's own channels: after the environment.
            return new Logger($config['name'] ?? $app->environment(), [$handler]);
        });
        // Long-running workers: send what a job or command logged when it ends, not hours later.
        $flush = function () {
            if ($this->app->resolved(LogHandler::class)) {
                $this->app->make(LogHandler::class)->flush();
            }
        };
        Events::listen([JobProcessed::class, JobFailed::class, CommandFinished::class], $flush);
        if (method_exists($this->app, 'terminating')) {
            $this->app->terminating($flush);
        }

        // Exceptions: through Laravel's handler, so dontReport and reportable() rules apply first.
        $this->callAfterResolving(ExceptionHandler::class, function ($handler) {
            if (method_exists($handler, 'reportable')) {
                $handler->reportable(function (Throwable $e) {
                    $this->app->make(ErrorReporter::class)->report($e);
                });
            }
        });
        // Queue workers: dedupe and cap per job. Not for the sync driver, which runs inside a request.
        Events::listen(JobProcessing::class, function (JobProcessing $e) {
            if ($e->connectionName !== 'sync') {
                $this->app->make(ErrorReporter::class)->reset();
            }
        });

        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->commands([ReportCommand::class, SyncScheduleCommand::class, ReleaseCommand::class]);

        Events::listen(ScheduledTaskStarting::class, [ScheduleMonitor::class, 'starting']);
        Events::listen(ScheduledTaskFinished::class, [ScheduleMonitor::class, 'finished']);
        Events::listen(ScheduledBackgroundTaskFinished::class, [ScheduleMonitor::class, 'backgroundFinished']);
        Events::listen(ScheduledTaskFailed::class, [ScheduleMonitor::class, 'failed']);

        if ($this->app['config']['codimetry-sdk.health.schedule'] ?? true) {
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
                $schedule->command('codimetry:report')->everyMinute()->runInBackground()->withoutOverlapping(5)
                    ->when(fn () => $this->app->make(Client::class)->enabled());
            });
        }
    }
}
