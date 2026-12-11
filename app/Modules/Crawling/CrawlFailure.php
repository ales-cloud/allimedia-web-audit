<?php

declare(strict_types=1);

namespace App\Modules\Crawling;

use RuntimeException;

final class CrawlFailure extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('Získání stránky bylo ukončeno: '.$reason);
    }
}
