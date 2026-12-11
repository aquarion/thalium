<?php

if (env('LOG_PREFIX')) {
    $logname = env('LOG_PREFIX').'-';
} else {
    $logname = '';
}

return [

    'channels' => [
        'single' => [
            'driver' => 'single',
            'path' => storage_path('logs/'.$logname.'laravel.log'),
            'level' => env('LOG_LEVEL', 'debug'),
            'replace_placeholders' => true,
        ],

        'errors' => [
            'driver' => 'single',
            'path' => storage_path('logs/'.$logname.'laravel.err.log'),
            'level' => 'warning',
        ],

        // PHP deprecation warnings: discarded unless LOG_DEPRECATIONS_CHANNEL names a channel
        // (LOG_DEPRECATIONS_STACK takes a comma-separated list). Defined here rather than left to
        // Laravel, which adds it at runtime to the base application's config: under Octane the log
        // manager reads each request's sandbox copy instead, finds no such channel, and logs
        // "Unable to create configured logger" at emergency level in place of the deprecation.
        'deprecations' => [
            'driver' => 'stack',
            'channels' => explode(',', (string) env('LOG_DEPRECATIONS_STACK', env('LOG_DEPRECATIONS_CHANNEL', 'null'))),
            'ignore_exceptions' => false,
        ],

        'daily' => [
            'driver' => 'daily',
            'path' => storage_path('logs/'.$logname.'laravel.log'),
            'level' => env('LOG_LEVEL', 'debug'),
            'days' => 14,
            'replace_placeholders' => true,
        ],
    ],

];
