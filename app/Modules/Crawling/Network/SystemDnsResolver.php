<?php

declare(strict_types=1);

namespace App\Modules\Crawling\Network;

use App\Modules\Crawling\Contracts\DnsResolver;
use App\Modules\Crawling\CrawlFailure;
use App\Modules\Security\UrlNormalizer;
use Closure;

final class SystemDnsResolver implements DnsResolver
{
    private Closure $lookup;

    public function __construct(private PublicIpPolicy $policy, ?Closure $lookup = null)
    {
        $this->lookup = $lookup ?? Closure::fromCallable(new DnsRecordLookup());
    }

    public function resolve(string $host): array
    {
        $pending = [$host];
        $seen = [];
        $addresses = [];
        while ($pending !== []) {
            $current = array_shift($pending);
            if (isset($seen[$current])) {
                continue;
            }
            if (count($seen) >= 8) {
                throw new CrawlFailure('dns_chain_limit');
            }
            $seen[$current] = true;
            $records = ($this->lookup)($current);
            if (!is_array($records) || $records === [] || count($records) > 32) {
                throw new CrawlFailure('dns_failed');
            }
            foreach ($records as $record) {
                if (in_array($record['type'] ?? '', ['A', 'AAAA'], true)) {
                    $ip = $record['ip'] ?? $record['ipv6'] ?? '';
                    $this->policy->assertAllowed($ip);
                    if (strtolower(rtrim($record['host'] ?? $current, '.')) === $current) {
                        $addresses[] = $ip;
                    }
                } elseif (($record['type'] ?? '') === 'CNAME') {
                    try {
                        $pending[] = (new UrlNormalizer())->normalize('https://'.($record['target'] ?? ''))->host;
                    } catch (\InvalidArgumentException) {
                        throw new CrawlFailure('dns_failed');
                    }
                }
            }
        }
        $addresses = array_values(array_unique($addresses));
        if ($addresses === [] || count($addresses) > 32) {
            throw new CrawlFailure('dns_failed');
        }
        // IPv4 preferujeme, ale nikdy neignorujeme nebezpečnou AAAA odpověď.
        usort($addresses, static fn (string $a, string $b): int => (int) str_contains($a, ':') <=> (int) str_contains($b, ':'));

        return $addresses;
    }
}
