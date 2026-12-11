<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Crawling\CrawlFailure;
use App\Modules\Crawling\Network\PublicIpPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PublicIpPolicyTest extends TestCase
{
    #[DataProvider('blockedAddresses')]
    public function test_odmita_neverejne_nebo_nejednoznacne_ip(string $ip): void
    {
        $this->expectException(CrawlFailure::class);
        (new PublicIpPolicy())->assertAllowed($ip);
    }

    public static function blockedAddresses(): array
    {
        return array_map(static fn (string $ip): array => [$ip], [
            '', 'localhost', '127.0.0.1', '127.255.255.255', '0.0.0.0', '0.1.2.3', '10.0.0.1',
            '100.64.0.1', '100.100.100.200', '100.127.255.255', '169.254.169.254', '169.254.170.2',
            '168.63.129.16', '172.16.0.1', '172.31.255.255', '192.168.0.1', '192.0.0.9', '192.0.2.1',
            '192.88.99.1', '198.18.0.1', '198.19.255.255', '198.51.100.1', '203.0.113.1', '224.0.0.1',
            '239.1.1.1', '240.0.0.1', '255.255.255.255', '2130706433', '127.1', '0177.0.0.1', '0x7f000001',
            '::', '::1', '::ffff:127.0.0.1', '::ffff:8.8.8.8', 'fc00::1', 'fdff::1', 'fe80::1', 'ff02::1',
            '64:ff9b::a00:1', '100::1', '2001::1', '2001:db8::1', '2002:7f00:1::', '3fff::1', '5f00::1',
            'fe80::1%eth0', '8.8.8.8:80', '[2606:4700:4700::1111]',
        ]);
    }

    #[DataProvider('publicAddresses')]
    public function test_povoluje_globalni_ip_bez_jakehokoli_spojeni(string $ip): void
    {
        (new PublicIpPolicy())->assertAllowed($ip);
        $this->assertTrue(true);
    }

    public static function publicAddresses(): array
    {
        return array_map(static fn (string $ip): array => [$ip], [
            '1.1.1.1', '8.8.8.8', '93.184.216.2', '100.128.0.1', '172.15.255.255', '172.32.0.1',
            '2606:4700:4700::1111', '2001:4860:4860::8888',
        ]);
    }
}
