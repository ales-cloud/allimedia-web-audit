<?php

declare(strict_types=1);

use App\Modules\Crawling\FetchLimits;

$value = static fn (string $name, int $default): int => getenv($name) === false ? $default : (int) getenv($name);
return FetchLimits::fromArray([
    'user_agent' => getenv('CRAWLER_USER_AGENT') ?: 'AllimediaWebAudit',
    'max_redirects' => $value('CRAWLER_MAX_REDIRECTS', 5),
    'connect_timeout_ms' => $value('CRAWLER_CONNECT_TIMEOUT_MS', 3000),
    'request_timeout_ms' => $value('CRAWLER_REQUEST_TIMEOUT_MS', 10000),
    'job_timeout_seconds' => $value('CRAWLER_JOB_TIMEOUT_SECONDS', 60),
    'max_body_bytes' => $value('CRAWLER_MAX_BODY_BYTES', 1048576),
    'max_attempts' => $value('CRAWLER_MAX_ATTEMPTS', 1),
    'requests_per_server_minute' => $value('CRAWLER_REQUESTS_PER_SERVER_MINUTE', 20),
]);
