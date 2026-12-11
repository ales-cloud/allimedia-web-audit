<?php

declare(strict_types=1);

return [
    'mode' => env('AUDIT_OPERATION_MODE', 'manual'),
    'live_enabled' => (bool) env('MANUAL_AUDITS_ENABLED', false),
    'registry_path' => env('MANUAL_ERASURE_REGISTRY', storage_path('app/private/manual-erasure-registry.json')),
    'max_file_bytes' => 131072,
];
