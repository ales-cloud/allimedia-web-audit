<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Crawling\CrawlFailure;
use App\Modules\Crawling\Network\DnsRecordLookup;
use App\Modules\Crawling\Network\PublicIpPolicy;
use App\Modules\Crawling\Network\SystemDnsResolver;
use NetDNS2\Packet\Response;
use NetDNS2\RR;
use PHPUnit\Framework\TestCase;

final class DnsRecordLookupTest extends TestCase
{
    private function response(array $answers = [], array $authority = [], array $additional = []): Response
    {
        $response = new Response(pack('nnnnnn', 1, 0x8180, 0, 0, 0, 0), 12);
        $response->answer = array_map(RR::fromString(...), $answers);
        $response->authority = array_map(RR::fromString(...), $authority);
        $response->additional = array_map(RR::fromString(...), $additional);
        return $response;
    }

    public function test_vsechny_oddily_bez_any_a_s_deduplikaci(): void
    {
        $types = [];
        $lookup = new DnsRecordLookup(function (string $host, string $type) use (&$types): Response {
            $this->assertSame('fixture.test.', $host);
            $types[] = $type;
            return $this->response(['fixture.test. 0 IN A 93.184.216.2'], ['ns.fixture.test. 0 IN AAAA 2001:4860:7::2'], ['glue.fixture.test. 0 IN A 8.8.8.8']);
        });
        $records = $lookup('fixture.test');
        $this->assertIsArray($records);
        $this->assertCount(3, $records);
        $this->assertSame(['A', 'AAAA', 'CNAME'], $types);
        $this->assertSame(['93.184.216.2'], (new SystemDnsResolver(new PublicIpPolicy(), $lookup(...)))->resolve('fixture.test'));
    }

    public function test_nodata_neni_selhanim_a_aaaa_zustava_zkontrolovane(): void
    {
        $lookup = new DnsRecordLookup(fn (string $host, string $type): Response => $this->response($type === 'A' ? ['fixture.test. 0 IN A 93.184.216.2'] : []));
        $this->assertSame(['93.184.216.2'], (new SystemDnsResolver(new PublicIpPolicy(), $lookup(...)))->resolve('fixture.test'));
    }

    public function test_nebezpecne_additional_ip_se_neignoruje(): void
    {
        $lookup = new DnsRecordLookup(fn (): Response => $this->response(['fixture.test. 0 IN A 93.184.216.2'], additional: ['ns.fixture.test. 0 IN A 10.0.0.1']));
        $this->expectException(CrawlFailure::class);
        (new SystemDnsResolver(new PublicIpPolicy(), $lookup(...)))->resolve('fixture.test');
    }

    public function test_cname_se_prevede_a_nebezpecna_aaaa_se_neignoruje(): void
    {
        $lookup = new DnsRecordLookup(fn (): Response => $this->response(['fixture.test. 0 IN CNAME alias.fixture.test.'], additional: ['alias.fixture.test. 0 IN AAAA ::1']));
        $this->expectException(CrawlFailure::class);
        (new SystemDnsResolver(new PublicIpPolicy(), $lookup(...)))->resolve('fixture.test');
    }

    public function test_selhani_aaaa_nepovoli_dilci_uspech_a(): void
    {
        $lookup = new DnsRecordLookup(function (string $host, string $type): Response {
            if ($type === 'AAAA') {
                throw new \NetDNS2\Exception('Fixture error');
            }
            return $this->response(['fixture.test. 0 IN A 93.184.216.2']);
        });
        $this->assertFalse($lookup('fixture.test'));
    }

    public function test_nadmerna_odpoved_se_odmitne_pred_zpracovanim(): void
    {
        $lookup = new DnsRecordLookup(fn (): Response => $this->response(array_fill(0, 33, 'fixture.test. 0 IN A 93.184.216.2')));
        $this->assertFalse($lookup('fixture.test'));
    }
}
