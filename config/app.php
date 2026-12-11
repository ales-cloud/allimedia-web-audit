<?php

declare(strict_types=1);

return [

    'name' => env('APP_NAME', 'Allimedia Web Audit'),
    'version' => '8.4.0',

    'env' => env('APP_ENV', 'production'),

    'debug' => (bool) env('APP_DEBUG', false),

    'url' => env('APP_URL', 'http://localhost'),

    'timezone' => 'UTC',

    'locale' => env('APP_LOCALE', 'cs'),

    'fallback_locale' => env('APP_FALLBACK_LOCALE', 'cs'),

    'faker_locale' => env('APP_FAKER_LOCALE', 'cs_CZ'),

    'cipher' => 'AES-256-CBC',

    'key' => env('APP_KEY'),

    'previous_keys' => [
        ...array_filter(
            explode(',', (string) env('APP_PREVIOUS_KEYS', ''))
        ),
    ],

    'maintenance' => [
        'driver' => env('APP_MAINTENANCE_DRIVER', 'file'),
        'store' => env('APP_MAINTENANCE_STORE', 'database'),
    ],

];
