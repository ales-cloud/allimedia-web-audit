<?php

declare(strict_types=1);

namespace App\Modules\Audit\Data;

final readonly class PageSnapshot
{
    /** @param array<string, list<string>> $headers
     * @param list<array<string, mixed>> $redirects
     * @param array{known_broken_links: int, known_targets: int, unverified_targets: int}|null $knownLinks
     * @param array<string, mixed>|null $facts
     * @param array<string, array<string, mixed>>|null $relations
     * @param array<string, int|bool>|null $network
     */
    public function __construct(
        public string $url,
        public int $httpStatus,
        public array $headers,
        public string $html,
        public array $redirects = [],
        public ?string $robotsState = null,
        public ?string $sitemapState = null,
        public ?array $knownLinks = null,
        public ?array $facts = null,
        public ?array $relations = null,
        public ?array $network = null,
    ) {
    }
}
