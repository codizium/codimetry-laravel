<?php

namespace Codizium\Codimetry;

use Codizium\Codimetry\Console\ReleaseCommand;
use Codizium\Codimetry\Console\ReportCommand;
use Codizium\Codimetry\Console\SyncScheduleCommand;
use Codizium\Codimetry\Scheduling\ScheduleInspector;
use Codizium\Codimetry\Scheduling\ScheduleMonitor;
use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Event as Events;
use Illuminate\Support\ServiceProvider;

class CodimetryServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/codimetry-sdk.php', 'codimetry-sdk');

        $this->app->singleton(Client::class, fn (Application $app) => new Client($app->make(\Illuminate\Http\Client\Factory::class), $app['config']['codimetry-sdk']));
        $this->app->singleton(Codimetry::class, fn (Application $app) => new Codimetry($app, $app->make(Client::class), $app['config']['codimetry-sdk']));
        $this->app->singleton(ScheduleMonitor::class, fn (Application $app) => new ScheduleMonitor(
            $app->make(Client::class), $app->make('cache.store'), $app->make('log'), $app['config']['codimetry-sdk.schedule'] ?? [],
        ));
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
