<?php

declare(strict_types=1);

return [
    // Pevná pojistka fáze 6: žádná konfigurace administrace ji nemůže zapnout.
    'paid_calls_available' => false,
    'test_adapter_enabled' => false,
    'allowed_modes' => ['manual'],
    'allowed_models' => [],
    'provider' => 'openai',
    'prices' => ['version' => 'not_configured', 'valid_from' => null, 'valid_until' => null, 'models' => []],
    'usd_czk_rate' => null,
    'export_part_bytes' => 32000,
    'export_max_bytes' => 4000000,
    'analysis_retention_days' => 30,
];
