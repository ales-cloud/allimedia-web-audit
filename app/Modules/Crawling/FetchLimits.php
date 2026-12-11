<?php

declare(strict_types=1);

namespace App\Modules\Crawling;

final readonly class FetchLimits
{
    public function __construct(
        public int $maxRedirects = 5,
        public int $connectTimeoutMs = 3000,
        public int $requestTimeoutMs = 10000,
        public int $jobTimeoutSeconds = 60,
        public int $maxBodyBytes = 1048576,
        public int $maxHeaderBytes = 16384,
        public int $maxAttempts = 1,
        public int $retryDelayMs = 500,
        public int $requestsPerServerMinute = 20,
        public string $userAgent = 'AllimediaWebAudit',
    ) {
        if ($maxRedirects < 0 || $maxRedirects > 10 || $connectTimeoutMs < 100 || $connectTimeoutMs > 10000
            || $requestTimeoutMs < $connectTimeoutMs || $requestTimeoutMs > 30000
            || $jobTimeoutSeconds < 1 || $jobTimeoutSeconds > 120 || $maxBodyBytes < 1024 || $maxBodyBytes > 2097152
            || $maxHeaderBytes < 1024 || $maxHeaderBytes > 32768 || $maxAttempts < 1 || $maxAttempts > 3
            || $retryDelayMs < 100 || $retryDelayMs > 2000 || $requestsPerServerMinute < 1 || $requestsPerServerMinute > 60
            || !preg_match('/^[a-zA-Z_-]{1,64}$/D', $userAgent)) {
            throw new CrawlFailure('invalid_limits');
        }
    }

    /** @param array<string, mixed> $config */
    public static function fromArray(array $config): self
    {
        return new self(
            (int) ($config['max_redirects'] ?? 5),
            (int) ($config['connect_timeout_ms'] ?? 3000),
            (int) ($config['request_timeout_ms'] ?? 10000),
            (int) ($config['job_timeout_seconds'] ?? 60),
            (int) ($config['max_body_bytes'] ?? 1048576),
            (int) ($config['max_header_bytes'] ?? 16384),
            (int) ($config['max_attempts'] ?? 1),
            (int) ($config['retry_delay_ms'] ?? 500),
            (int) ($config['requests_per_server_minute'] ?? 20),
            (string) ($config['user_agent'] ?? 'AllimediaWebAudit'),
        );
    }
}
