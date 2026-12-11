<?php

declare(strict_types=1);

namespace App\Modules\Crawling\Data;

final readonly class HttpResponse
{
    /** @param array<string, list<string>> $headers
     * @param array<string, int|bool> $observations
     */
    public function __construct(
        public int $status,
        public array $headers,
        public string $body,
        public int $transferredBytes,
        public float $durationMs,
        public string $peerIp,
        public array $observations = [],
    ) {
    }
}
