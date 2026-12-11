<?php

declare(strict_types=1);

return [
    'public_enabled' => (bool) env('PUBLIC_AUDITS_ENABLED', false),
    'browser_enabled' => (bool) env('BROWSER_WORKER_ENABLED', false),
    'public_max_categories' => (int) env('PUBLIC_MAX_CATEGORIES', 2),
    'public_max_pages' => (int) env('PUBLIC_MAX_PAGES', 25),
    'anonymous_ttl_hours' => (int) env('ANONYMOUS_REPORT_TTL_HOURS', 48),
    'verified_ttl_days' => (int) env('VERIFIED_REPORT_TTL_DAYS', 14),
    'protected_domains' => array_filter(explode(',', (string) env('PROTECTED_AUDIT_DOMAINS', 'allimedia.cz'))),
    'rules_version' => '1',
    'score_version' => '1',
    'display_timezone' => 'Europe/Prague',
    'branding_logo' => 'images/branding/logo-green_trans-bg-webp.webp',
    'branding_icon' => 'images/branding/ico-green_transp-bg.webp',
];
