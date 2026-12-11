<?php

declare(strict_types=1);

return [
    'enforce' => env('APP_ENV') === 'production',
    'trusted_proxies' => array_values(array_filter(array_map('trim', explode(',', (string) env('TRUSTED_PROXIES', ''))))),
    'minimum_disk_bytes' => (int) env('OPERATIONS_MIN_DISK_BYTES', 536870912),
    'queue_warning' => (int) env('OPERATIONS_QUEUE_WARNING', 20),
];
