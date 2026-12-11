<?php

declare(strict_types=1);

if (!app()->environment('testing') || config('database.connections.pgsql.database') !== 'allimedia_audit_test'
    || !str_starts_with(config('database.redis.options.prefix'), 'allimedia_manual_tests_') || getenv('MANUAL_LIVE_TEST') !== '1') {
    throw new RuntimeException('Živý fixture režim vyžaduje izolovanou testovací DB a prefix.');
}
config(['manual.live_enabled' => true, 'crawler.enabled' => true, 'audit_pipeline.enabled' => true,
    'browser_audit.enabled' => true, 'browser_audit.queue_enabled' => true, 'browser_audit.live_enabled' => true,
    'browser_audit.queue_worker' => true, 'pdf_reports.enabled' => true]);
