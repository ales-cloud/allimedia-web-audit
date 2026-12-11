<?php

declare(strict_types=1);

$manual = env('APP_ENV') === 'local' && env('AUDIT_OPERATION_MODE', 'manual') === 'manual'
    && (bool) env('MANUAL_AUDITS_ENABLED', false) && (bool) env('MANUAL_BROWSER_ENABLED', false);

return [
    // Zapnutí vyžaduje samostatné provozní schválení; veřejný browser zůstává zakázaný.
    'enabled' => $manual,
    'live_enabled' => $manual,
    'queue_enabled' => $manual,
    'max_pending' => 10,
    'queue_wait_seconds' => 120,
    'queue_worker' => (bool) env('BROWSER_QUEUE_CONSUMER', false),
    'lighthouse_enabled' => false,
    'external_resource_hosts' => [],
    'socket' => '/run/browser/worker.sock',
    'max_sessions' => 1,
    'max_urls' => 1,
    'max_seconds' => 30,
    'max_audit_seconds' => 60,
    'max_input_bytes' => 524288,
    'max_requests' => 40,
    'max_image_bytes' => 1048576,
    'max_total_bytes' => 4194304,
    'max_full_height' => 5000,
    'max_screenshots' => 4,
    'retries' => 0,
    'default_viewports' => ['desktop', 'mobile'],
    'viewports' => ['desktop' => [1440, 900], 'mobile' => [390, 844], 'mobile_small' => [375, 812], 'tablet' => [768, 1024]],
    'public_screenshots' => false,
    'method_version' => '7.1.0-snapshot.1',
    'network_emulation' => 'none',
    'cpu_emulation' => 'none',
    'device_scale_factor' => 1,
];
