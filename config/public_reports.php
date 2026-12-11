<?php

declare(strict_types=1);

return [
    'fixtures_enabled' => (bool) env('AUDIT_FIXTURES_ENABLED', env('APP_ENV') === 'local'),
    'fixture_run_id' => env('REPORTS_TEST_PREFIX'),
    'verification_minutes' => 30,
    'privacy_version' => '2026-10-08.1',
    'consent_version' => '2026-10-08.1',
    'consent_text' => 'Souhlasím, aby mi Allimedia zasílala novinky a nabídky svých služeb e-mailem. Souhlas je dobrovolný a mohu jej kdykoli odvolat.',
    'unverified_lead_hours' => 24,
    'verified_lead_days' => 30,
    'marketing_lead_days' => 180,
    'categories' => [
        'technical' => ['label' => 'Zdraví webu', 'description' => 'HTTP, přesměrování, odkazy a technologie', 'icon' => 'shield-check', 'available' => true],
        'seo' => ['label' => 'SEO', 'description' => 'Obsah a dohledatelnost, metadata, obrázky a hreflang', 'icon' => 'search', 'available' => true],
        'aeo' => ['label' => 'AEO / GEO / LLMO', 'description' => 'AI robots, entity, důvěryhodnost a obsahové signály', 'icon' => 'sparkles', 'available' => true],
    ],
];
