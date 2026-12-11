<?php

declare(strict_types=1);

namespace App\Modules\Crawling;

use App\Modules\Crawling\Contracts\PageFetcher;
use App\Modules\Crawling\Data\FetchResult;
use App\Modules\Crawling\Runtime\UnixRpcClient;
use App\Modules\Security\NormalizedUrl;

final class IsolatedPageFetcher implements PageFetcher
{
    public function __construct(private UnixRpcClient $client, private bool $enabled)
    {
    }

    public function fetch(NormalizedUrl $url, bool $allowProtected = false): FetchResult
    {
        if (!$this->enabled) {
            throw new CrawlFailure('crawler_disabled');
        }
        return FetchResult::fromWire($this->client->call([
            'operation' => 'fetch', 'url' => $url->value, 'allow_protected' => $allowProtected,
        ]));
    }
}
