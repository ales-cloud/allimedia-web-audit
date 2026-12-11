<?php

declare(strict_types=1);

namespace App\Modules\Integrations\PageSpeed;

use App\Modules\Crawling\CrawlFailure;

final class DisabledPageSpeedProvider implements PageSpeedProvider
{
    public function measure(string $url, string $strategy): PageSpeedResult
    {
        throw new CrawlFailure('pagespeed_disabled');
    }
}
