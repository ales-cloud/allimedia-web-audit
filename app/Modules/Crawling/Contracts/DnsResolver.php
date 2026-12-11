<?php

declare(strict_types=1);

namespace App\Modules\Crawling\Contracts;

interface DnsResolver
{
    /** @return list<string> */
    public function resolve(string $host): array;
}
