<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Crawling\Contracts\DnsResolver;
use App\Modules\Crawling\Contracts\HttpTransport;
use App\Modules\Crawling\CrawlFailure;
use App\Modules\Crawling\Data\FetchResult;
use App\Modules\Crawling\Data\HttpResponse;
use App\Modules\Crawling\FetchLimits;
use App\Modules\Crawling\Network\PublicIpPolicy;
use App\Modules\Crawling\SafePageFetcher;
use App\Modules\Crawling\ServerBudget;
use App\Modules\Security\ProtectedDomainPolicy;
use App\Modules\Security\UrlNormalizer;
use PHPUnit\Framework\TestCase;

final class SafePageFetcherTest extends TestCase
{
    private function fetcher(DnsResolver $dns, HttpTransport $http, ?FetchLimits $limits = null): SafePageFetcher
    {
        return new SafePageFetcher(new UrlNormalizer(), new ProtectedDomainPolicy([]), $dns, new PublicIpPolicy(), $http, $limits ?? new FetchLimits(), new ServerBudget());
    }

    public function test_pinning_a_rebinding_na_dalsim_redirectu(): void
    {
        $dns = $this->createMock(DnsResolver::class);
        $dns->expects($this->exactly(2))->method('resolve')->with('fixture.test')->willReturnOnConsecutiveCalls(['93.184.216.2'], ['127.0.0.1']);
        $http = $this->createMock(HttpTransport::class);
        $http->expects($this->once())->method('request')->with($this->anything(), '93.184.216.2', $this->anything())
            ->willReturn(new HttpResponse(302, ['location' => ['/other']], '', 100, 1, '93.184.216.2'));
        $result = $this->fetcher($dns, $http)->fetch((new UrlNormalizer())->normalize('http://fixture.test/'));
        $this->assertSame('blocked_ip', $result->errorCode);
        $this->assertCount(1, $result->redirects);
        $this->assertSame('', $result->html);
    }

    public function test_vlastnik_neobejde_ip_politiku(): void
    {
        $dns = $this->createStub(DnsResolver::class);
        $dns->method('resolve')->willReturn(['10.0.0.1']);
        $http = $this->createMock(HttpTransport::class);
        $http->expects($this->never())->method('request');
        $result = $this->fetcher($dns, $http)->fetch((new UrlNormalizer())->normalize('https://allimedia.cz/'), true);
        $this->assertSame('blocked_ip', $result->errorCode);
    }

    public function test_verejne_chranena_domena_nevyvola_ani_dns(): void
    {
        $dns = $this->createMock(DnsResolver::class);
        $dns->expects($this->never())->method('resolve');
        $http = $this->createMock(HttpTransport::class);
        $http->expects($this->never())->method('request');
        $result = $this->fetcher($dns, $http)->fetch((new UrlNormalizer())->normalize('https://ALLIMEDIA.CZ./'));
        $this->assertSame('blocked_url_or_domain', $result->errorCode);
    }

    public function test_opakovani_je_omezene_a_pouze_pro_transportni_chyby(): void
    {
        $dns = $this->createStub(DnsResolver::class);
        $dns->method('resolve')->willReturn(['93.184.216.2']);
        $http = $this->createMock(HttpTransport::class);
        $http->expects($this->exactly(2))->method('request')->willThrowException(new CrawlFailure('timeout'));
        $result = $this->fetcher($dns, $http, new FetchLimits(maxAttempts: 2, retryDelayMs: 100))->fetch((new UrlNormalizer())->normalize('http://fixture.test/'));
        $this->assertSame('timeout', $result->errorCode);
    }

    public function test_result_ma_bezpecny_wire_format_a_snapshot(): void
    {
        $result = new FetchResult('http://fixture.test/', 'http://fixture.test/', 200, ['content-type' => ['text/html']], html: '<p>Žluťoučký</p>');
        $wire = $result->toWire();
        $this->assertArrayNotHasKey('html', $wire);
        $restored = FetchResult::fromWire($wire);
        $this->assertSame($result->html, $restored->toSnapshot()->html);
        $this->assertSame($result->finalUrl, $restored->toSnapshot()->url);
    }

    public function test_limit_pozadavku_plati_i_pro_stejnou_ip_pod_jinym_hostitelem(): void
    {
        $budget = new ServerBudget();
        $budget->consume('ip:93.184.216.2', 1);
        $this->expectException(CrawlFailure::class);
        $budget->consume('ip:93.184.216.2', 1);
    }

    public function test_windows_1250_se_prevede_bez_ztraty_ceskeho_textu(): void
    {
        $dns = $this->createStub(DnsResolver::class);
        $dns->method('resolve')->willReturn(['93.184.216.2']);
        $http = $this->createStub(HttpTransport::class);
        $http->method('request')->willReturn(new HttpResponse(200, ['content-type' => ['text/html; charset=windows-1250']], iconv('UTF-8', 'windows-1250', 'Žluťoučký kůň'), 100, 1, '93.184.216.2'));
        $result = $this->fetcher($dns, $http)->fetch((new UrlNormalizer())->normalize('http://fixture.test/'));
        $this->assertNull($result->errorCode);
        $this->assertSame('Žluťoučký kůň', $result->html);
    }

    public function test_neplatny_wire_format_se_odmitne(): void
    {
        $this->expectException(CrawlFailure::class);
        FetchResult::fromWire(['body_base64' => []]);
    }

    public function test_nulovy_redirect_limit_a_neplatne_limity(): void
    {
        $this->assertSame(0, (new FetchLimits(maxRedirects: 0))->maxRedirects);
        $this->expectException(CrawlFailure::class);
        new FetchLimits(maxBodyBytes: 1000000000);
    }

    public function test_scope_na_redirectu_nepovoli_www_ani_dalsi_dns(): void
    {
        $dns = $this->createMock(DnsResolver::class);
        $dns->expects($this->once())->method('resolve')->willReturn(['93.184.216.2']);
        $http = $this->createMock(HttpTransport::class);
        $http->expects($this->once())->method('request')->willReturn(new HttpResponse(302, ['location' => ['http://www.example.com/']], '', 100, 1, '93.184.216.2'));
        $reservations = 0;
        $result = $this->fetcher($dns, $http)->fetchResource((new UrlNormalizer())->normalize('http://example.com/'), true, 'html', 'example.com', function () use (&$reservations): void {
            $reservations++;
        });
        $this->assertSame('out_of_scope', $result->errorCode);
        $this->assertSame(1, $reservations);
    }

    public function test_odmitnuta_rezervace_zabrani_http_pozadavku(): void
    {
        $dns = $this->createStub(DnsResolver::class);
        $dns->method('resolve')->willReturn(['93.184.216.2']);
        $http = $this->createMock(HttpTransport::class);
        $http->expects($this->never())->method('request');
        $result = $this->fetcher($dns, $http)->fetchResource((new UrlNormalizer())->normalize('http://example.com/'), true, 'html', 'example.com', static function (): void {
            throw new CrawlFailure('quota_denied');
        });
        $this->assertSame('quota_denied', $result->errorCode);
    }

    public function test_kazdy_retry_potrebuje_novou_rezervaci(): void
    {
        $dns = $this->createStub(DnsResolver::class);
        $dns->method('resolve')->willReturn(['93.184.216.2']);
        $http = $this->createMock(HttpTransport::class);
        $http->expects($this->exactly(2))->method('request')->willThrowException(new CrawlFailure('timeout'));
        $reservations = 0;
        $result = $this->fetcher($dns, $http, new FetchLimits(maxAttempts: 2, retryDelayMs: 100))->fetchResource((new UrlNormalizer())->normalize('http://example.com/'), true, 'html', 'example.com', function () use (&$reservations): void {
            $reservations++;
        });
        $this->assertSame('timeout', $result->errorCode);
        $this->assertSame(2, $reservations);
    }

    public function test_sitemap_gzip_se_prenasi_bez_automaticke_dekomprese(): void
    {
        $body = gzencode('<urlset/>');
        $dns = $this->createStub(DnsResolver::class);
        $dns->method('resolve')->willReturn(['93.184.216.2']);
        $http = $this->createStub(HttpTransport::class);
        $http->method('request')->willReturn(new HttpResponse(200, ['content-type' => ['application/gzip']], $body, 100, 1, '93.184.216.2'));
        $result = $this->fetcher($dns, $http)->fetchResource((new UrlNormalizer())->normalize('http://example.com/map.xml.gz'), true, 'sitemap', 'example.com', static function (): void {
        });
        $this->assertNull($result->errorCode);
        $this->assertSame($body, FetchResult::fromWire($result->toWire())->html);
    }

    public function test_llms_txt_ma_stejny_pinning_scope_a_ssrf_ochranu(): void
    {
        $dns = $this->createMock(DnsResolver::class);
        $dns->expects($this->once())->method('resolve')->with('example.com')->willReturn(['93.184.216.2']);
        $http = $this->createMock(HttpTransport::class);
        $http->expects($this->once())->method('request')->with($this->anything(), '93.184.216.2', $this->anything())
            ->willReturn(new HttpResponse(302, ['location' => ['http://169.254.169.254/latest/']], '', 100, 1, '93.184.216.2'));
        $result = $this->fetcher($dns, $http)->fetchResource((new UrlNormalizer())->normalize('http://example.com/llms.txt'), true, 'llms', 'example.com', static function (): void {
        });
        $this->assertSame('blocked_url_or_domain', $result->errorCode);
        $this->assertSame('', $result->html);
    }

    public function test_llms_markdown_projde_transportem_bez_spousteni_odkazu(): void
    {
        $body = "# Projekt\n\n> Popis\n\n[Soukromý cíl](http://127.0.0.1/)";
        $dns = $this->createStub(DnsResolver::class);
        $dns->method('resolve')->willReturn(['93.184.216.2']);
        $http = $this->createMock(HttpTransport::class);
        $http->expects($this->once())->method('request')->willReturn(new HttpResponse(200, ['content-type' => ['text/markdown']], $body, strlen($body), 1, '93.184.216.2'));
        $result = $this->fetcher($dns, $http)->fetchResource((new UrlNormalizer())->normalize('http://example.com/llms.txt'), true, 'llms', 'example.com', static function (): void {
        });
        $this->assertNull($result->errorCode);
        $this->assertSame($body, $result->html);
    }
}
