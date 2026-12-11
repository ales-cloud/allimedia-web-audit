<?php

declare(strict_types=1);

namespace App\Modules\Crawling\Contracts;

use App\Modules\Crawling\Data\HttpResponse;
use App\Modules\Security\NormalizedUrl;

interface HttpTransport
{
    public function request(NormalizedUrl $url, string $ip, int $timeoutMs, string $method = 'GET'): HttpResponse;
}
