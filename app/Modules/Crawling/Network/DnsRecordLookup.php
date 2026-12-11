<?php

declare(strict_types=1);

namespace App\Modules\Crawling\Network;

use Closure;
use NetDNS2\Packet\Response;
use NetDNS2\Resolver;
use NetDNS2\RR\A;
use NetDNS2\RR\AAAA;
use NetDNS2\RR\CNAME;

final class DnsRecordLookup
{
    /** @var Closure(string, string): Response */
    private Closure $query;

    /** @param (Closure(string, string): Response)|null $query */
    public function __construct(?Closure $query = null)
    {
        if ($query !== null) {
            $this->query = $query;
            return;
        }
        $server = getenv('CRAWLER_DNS_IP') ?: '1.1.1.1';
        (new PublicIpPolicy())->assertAllowed($server);
        $resolver = new Resolver(['nameservers' => [$server], 'timeout' => 1.0, 'use_cache' => false, 'dnssec_cd_flag' => false]);
        $this->query = $resolver->query(...);
    }

    /** @return list<array<string, string>>|false */
    public function __invoke(string $host): array|false
    {
        $records = [];
        try {
            // Nativní PHP kvůli additional záznamům přidává ANY; zde zachováme všechny oddíly bez tohoto dotazu.
            foreach (['A', 'AAAA', 'CNAME'] as $type) {
                $response = ($this->query)($host.'.', $type);
                $received = [...$response->answer, ...$response->authority, ...$response->additional];
                if (count($received) > 32) {
                    return false;
                }
                foreach ($received as $record) {
                    $mapped = ['host' => strtolower(rtrim((string) $record->name, '.')), 'type' => $record->type->label()];
                    if ($record instanceof A) {
                        $mapped['ip'] = (string) $record->address;
                    } elseif ($record instanceof AAAA) {
                        $mapped['ipv6'] = (string) $record->address;
                    } elseif ($record instanceof CNAME) {
                        $mapped['target'] = (string) $record->cname;
                    } else {
                        continue;
                    }
                    $records[json_encode($mapped, JSON_THROW_ON_ERROR)] = $mapped;
                    if (count($records) > 32) {
                        return false;
                    }
                }
            }
        } catch (\NetDNS2\Exception) {
            return false;
        }
        return array_values($records);
    }
}
