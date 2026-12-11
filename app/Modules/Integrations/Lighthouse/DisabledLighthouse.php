<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Lighthouse;

use App\Modules\Crawling\CrawlFailure;

final class DisabledLighthouse
{
    public function measure(string $url): never
    {
        throw new CrawlFailure('lighthouse_unverified');
    }
}
