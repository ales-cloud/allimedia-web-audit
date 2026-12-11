<?php

declare(strict_types=1);

return [
    'enabled' => (bool) env('LEADS_INTEGRATION_ENABLED', false),
    'legal_approved' => (bool) env('LEADS_INTEGRATION_LEGAL_APPROVED', false),
    'page_size' => 20,
    'max_response_bytes' => 131072,
    'max_contacts' => 500,
    'requests_per_minute' => 30,
    'clock_skew_seconds' => 120,
    'tombstone_days' => 30,
    'ledger_required' => (bool) env('LEADS_LEDGER_REQUIRED', env('APP_ENV') === 'production'),
    'ledger_path' => env('LEADS_LEDGER_PATH', storage_path('app/private/privacy/erasure-ledger.json')),
];
