<?php

declare(strict_types=1);

return [
    'name' => 'Allimedia Web Audit',
    'domain' => null,
    'path' => 'admin/horizon',
    'use' => 'default',
    'prefix' => env('HORIZON_PREFIX', 'allimedia_horizon:'),
    'middleware' => ['web', 'auth', 'owner', 'owner.mfa'],
    'waits' => ['redis:default' => 60],
    'trim' => ['recent' => 60, 'pending' => 60, 'completed' => 60, 'recent_failed' => 1440, 'failed' => 1440, 'monitored' => 1440],
    'silenced' => [],
    'silenced_tags' => [],
    'metrics' => ['trim_snapshots' => ['job' => 24, 'queue' => 24]],
    'fast_termination' => false,
    'memory_limit' => 64,
    'defaults' => [
        'supervisor-1' => [
            'connection' => 'redis',
            'queue' => ['default', 'audits'],
            'balance' => 'simple',
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 1000,
            'memory' => 128,
            'tries' => 3,
            'timeout' => 90,
            'nice' => 0,
        ],
    ],
    'environments' => ['local' => ['supervisor-1' => []], 'production' => ['supervisor-1' => []], 'testing' => ['supervisor-1' => []]],
];
