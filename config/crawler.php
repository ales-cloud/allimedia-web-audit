<?php

declare(strict_types=1);

return [
    'user_agent' => env('CRAWLER_USER_AGENT', 'AllimediaWebAudit'),
    'enabled' => (bool) env('AUDIT_CRAWLER_ENABLED', false),
    'socket' => '/run/crawler/worker.sock',
    'max_redirects' => (int) env('CRAWLER_MAX_REDIRECTS', 5),
    'connect_timeout_ms' => (int) env('CRAWLER_CONNECT_TIMEOUT_MS', 3000),
    'request_timeout_ms' => (int) env('CRAWLER_REQUEST_TIMEOUT_MS', 10000),
    'job_timeout_seconds' => (int) env('CRAWLER_JOB_TIMEOUT_SECONDS', 60),
    'max_body_bytes' => (int) env('CRAWLER_MAX_BODY_BYTES', 1048576),
    'max_header_bytes' => 16384,
    'max_urls' => (int) env('CRAWLER_MAX_URLS', 1),
    'max_attempts' => (int) env('CRAWLER_MAX_ATTEMPTS', 1),
    'retry_delay_ms' => 500,
    'requests_per_server_minute' => (int) env('CRAWLER_REQUESTS_PER_SERVER_MINUTE', 20),
    'requests_per_ip_minute' => (int) env('CRAWLER_REQUESTS_PER_IP_MINUTE', 5),
    'audits_per_domain_hour' => (int) env('CRAWLER_AUDITS_PER_DOMAIN_HOUR', 3),
    'max_concurrent' => (int) env('CRAWLER_MAX_CONCURRENT', 1),
];
