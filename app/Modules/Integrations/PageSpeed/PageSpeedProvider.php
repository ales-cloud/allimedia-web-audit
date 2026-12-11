<?php

declare(strict_types=1);

namespace App\Modules\Integrations\PageSpeed;

interface PageSpeedProvider
{
    public function measure(string $url, string $strategy): PageSpeedResult;
}
