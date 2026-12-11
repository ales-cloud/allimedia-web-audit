<?php

declare(strict_types=1);

namespace App\Modules\Crawling\Contracts;

use App\Modules\Crawling\Data\FetchResult;
use App\Modules\Security\NormalizedUrl;

interface PageFetcher
{
    public function fetch(NormalizedUrl $url, bool $allowProtected = false): FetchResult;
}
