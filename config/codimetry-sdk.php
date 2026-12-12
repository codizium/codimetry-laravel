<?php

return [

    /*
    | Where Codimetry runs, and this environment's project key (Projects → API keys). The key decides
    | the project and environment, so each environment gets its own key. Without a key the SDK does
    | nothing, which keeps local development quiet.
    */
    'url' => env('CODIMETRY_URL'),
    'key' => env('CODIMETRY_KEY'),
    'enabled' => env('CODIMETRY_ENABLED', true),

    // Seconds. Reports run from the scheduler, never in a web request, but keep them short anyway.
    'timeout' => (float) env('CODIMETRY_TIMEOUT', 5),

    // Sent with every health report. Falls back to config('app.version') when unset.
    'app_version' => env('CODIMETRY_APP_VERSION'),

    'health' => [
        // Adds `codimetry:report` to your schedule, every minute, in the background.
        'schedule' => true,

        // Built-in checks. Add your own with Codimetry::check('ext:paystack', fn () => ...).
        'checks' => [
            'database' => ['enabled' => true, 'connections' => [null]], // null = default connection
            'cache' => ['enabled' => true, 'store' => null],
            'queue' => [
                'enabled' => true,
                'connection' => null,
                'queues' => ['default'],
                'backlog_degraded' => 1000,       // jobs waiting
                'oldest_job_degraded' => 600,     // seconds the oldest job has waited
                'failed_last_hour_degraded' => 10,
            ],
            'scheduler' => ['enabled' => true, 'stale_after' => 180], // seconds since a task last started
            'mail' => ['enabled' => false],    // SMTP only: opens a TCP connection to the mail host
        ],
    ],

    'schedule' => [
        // Ping a check-in when each scheduled task starts, finishes or fails.
        'monitor' => true,
        // Default grace period sent by codimetry:sync-schedule; null lets Codimetry choose.
        'grace_seconds' => null,
        // Slugs (or commands) never monitored or synced.
        'exclude' => [],
    ],

];
