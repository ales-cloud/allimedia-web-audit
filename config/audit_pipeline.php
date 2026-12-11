<?php

declare(strict_types=1);

return [
    'enabled' => (bool) env('INTERNAL_AUDITS_ENABLED', false),
    'max_pages' => min(25, max(1, (int) env('AUDIT_MAX_PAGES', 5))),
    'max_discovered' => min(100, max(1, (int) env('AUDIT_MAX_DISCOVERED', 100))),
    'max_depth' => min(5, max(0, (int) env('AUDIT_MAX_DEPTH', 2))),
    'max_seconds' => min(600, max(30, (int) env('AUDIT_MAX_SECONDS', 180))),
    'max_bytes' => min(33554432, max(2097152, (int) env('AUDIT_MAX_BYTES', 8388608))),
    'max_requests' => min(100, max(1, (int) env('AUDIT_MAX_REQUESTS', 30))),
    'max_concurrent' => min(4, max(1, (int) env('AUDIT_MAX_CONCURRENT', 1))),
    'domain_hour' => min(10, max(1, (int) env('AUDIT_DOMAIN_HOUR', 3))),
    'host_minute' => min(60, max(1, (int) env('AUDIT_HOST_MINUTE', 20))),
    'server_minute' => min(60, max(1, (int) env('AUDIT_SERVER_MINUTE', 20))),
    'max_sitemaps' => 4,
    'max_sitemap_depth' => 2,
    'max_xml_bytes' => 1048576,
    'max_gzip_bytes' => 262144,
    'max_gzip_ratio' => 20,
    'user_agent' => env('CRAWLER_USER_AGENT', 'AllimediaWebAudit'),
    'psl_max_age_days' => 30,
    'max_images' => 5,
    'rules_version' => '7.2.0',
];
