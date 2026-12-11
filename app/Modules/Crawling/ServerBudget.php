<?php

declare(strict_types=1);

namespace App\Modules\Crawling;

final class ServerBudget
{
    /** @var array<string, array{count: int, expires: int}> */
    private array $entries = [];

    public function consume(string $key, int $limit): void
    {
        $now = time();
        $this->entries = array_filter($this->entries, static fn (array $entry): bool => $entry['expires'] > $now);
        if (!isset($this->entries[$key])) {
            if (count($this->entries) >= 4096) {
                throw new CrawlFailure('server_budget_capacity');
            }
            $this->entries[$key] = ['count' => 0, 'expires' => $now + 60];
        }
        if (++$this->entries[$key]['count'] > $limit) {
            throw new CrawlFailure('server_rate_limit');
        }
    }
}
