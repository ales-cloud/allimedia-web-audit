<?php

declare(strict_types=1);

return [
    // Bez síťového adaptéru, účtu, API klíče a účtování. Aktivace není možná přepínačem.
    'enabled' => false,
    'strategies' => ['mobile', 'desktop'],
    'timeout_seconds' => 15,
    'max_requests_daily' => 0,
    'max_response_bytes' => 1048576,
    'quotas_verified_at' => null,
    'billing_verified_at' => null,
];
