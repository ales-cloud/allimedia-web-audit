<?php

declare(strict_types=1);

namespace App\Modules\Crawling;

use App\Modules\Crawling\Data\FetchResult;
use App\Modules\Crawling\Runtime\UnixRpcClient;
use App\Modules\Security\NormalizedUrl;
use Closure;

class ResourceFetcher
{
    public function fetch(NormalizedUrl $url, string $kind, string $host, Closure $permit): FetchResult
    {
        if (!config('crawler.enabled') || !config('audit_pipeline.enabled')) {
            throw new CrawlFailure('crawler_disabled');
        }
        return FetchResult::fromWire((new UnixRpcClient(config('crawler.socket'), 70))->call([
            'operation' => 'resource', 'url' => $url->value, 'kind' => $kind, 'scope_host' => $host, 'allow_protected' => true,
        ], $permit));
    }
}
