<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Crawling\CrawlFailure;
use App\Modules\Crawling\Network\PublicIpPolicy;
use App\Modules\Crawling\Network\SystemDnsResolver;
use PHPUnit\Framework\TestCase;

final class DnsResolverTest extends TestCase
{
    public function test_smisena_dns_odpoved_se_odmita_cela(): void
    {
        $dns = new SystemDnsResolver(new PublicIpPolicy(), static fn (): array => [
            ['type' => 'A', 'ip' => '93.184.216.2'], ['type' => 'AAAA', 'ipv6' => '::ffff:127.0.0.1'],
        ]);
        $this->expectException(CrawlFailure::class);
        $dns->resolve('fixture.test');
    }

    public function test_cname_cil_se_kontroluje_a_glue_ip_neni_cil(): void
    {
        $dns = new SystemDnsResolver(new PublicIpPolicy(), static fn (string $host): array => $host === 'fixture.test' ? [
            ['type' => 'CNAME', 'target' => 'alias.fixture.test.'],
            ['host' => 'ns.fixture.test', 'type' => 'A', 'ip' => '8.8.8.8'],
        ] : [['host' => $host, 'type' => 'A', 'ip' => '93.184.216.2']]);
        $this->assertSame(['93.184.216.2'], $dns->resolve('fixture.test'));
    }

    public function test_nebezpecna_glue_ip_se_take_odmita(): void
    {
        $dns = new SystemDnsResolver(new PublicIpPolicy(), static fn (): array => [
            ['type' => 'A', 'ip' => '93.184.216.2'], ['host' => 'ns.fixture.test', 'type' => 'A', 'ip' => '10.0.0.1'],
        ]);
        $this->expectException(CrawlFailure::class);
        $dns->resolve('fixture.test');
    }

    public function test_prazdna_odpoved_a_cname_cyklus_nepovoli_spojeni(): void
    {
        foreach ([[], [['type' => 'CNAME', 'target' => 'fixture.test.']]] as $records) {
            try {
                (new SystemDnsResolver(new PublicIpPolicy(), static fn (): array => $records))->resolve('fixture.test');
                $this->fail('Neplatná DNS odpověď nebyla odmítnutá.');
            } catch (CrawlFailure $exception) {
                $this->assertSame('dns_failed', $exception->reason);
            }
        }
    }
}
