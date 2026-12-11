<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Crawling\BrowserResourcePolicy;
use App\Modules\Crawling\Contracts\DnsResolver;
use App\Modules\Crawling\Contracts\HttpTransport;
use App\Modules\Crawling\CrawlFailure;
use App\Modules\Crawling\Data\HttpResponse;
use App\Modules\Crawling\FetchLimits;
use App\Modules\Crawling\Network\PublicIpPolicy;
use App\Modules\Crawling\SafePageFetcher;
use App\Modules\Crawling\ServerBudget;
use App\Modules\Security\ProtectedDomainPolicy;
use App\Modules\Security\UrlNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BrowserResourcePolicyTest extends TestCase
{
    public static function resources(): array
    {
        return [['document', '/stranka'], ['stylesheet', '/assets/main.css?v=2026.1'], ['script', '/assets/main.mjs'], ['image', '/assets/image.webp'], ['font', '/assets/font.woff2']];
    }

    #[DataProvider('resources')]
    public function test_povolene_static_nezavisi_na_laravel_containeru(string $type, string $path): void
    {
        $policy = new BrowserResourcePolicy('fixture.test', ['cdn.fixture.test']);
        $policy->assertAllowed((new UrlNormalizer())->normalize('https://fixture.test'.$path), $type);
        if ($type !== 'document') {
            $policy->assertAllowed((new UrlNormalizer())->normalize('https://cdn.fixture.test'.$path), $type);
        }
        $this->addToAssertionCount(1);
    }

    public static function denied(): array
    {
        return [['document', 'https://cdn.fixture.test/'], ['image', 'https://other.fixture.test/image.png'], ['fetch', 'https://fixture.test/app.js'], ['xhr', 'https://fixture.test/app.js'],
            ['stylesheet', 'https://fixture.test/admin/delete.css'], ['script', 'https://fixture.test/api/delete.js'], ['image', 'https://fixture.test/image.png?token=x'],
            ['image', 'https://fixture.test/image.png?v=x&v=y'], ['image', 'https://fixture.test/image.png?v=%31'], ['image', 'https://fixture.test/image.png?v[]=1'],
            ['document', 'https://fixture.test/?v=1'], ['image', 'https://fixture.test/image.php'], ['image', 'https://fixture.test:8080/image.png'], ['image', 'https://allimedia.cz/image.png']];
    }

    #[DataProvider('denied')]
    public function test_nepovolene_endpointy_odmitne_pred_dns(string $type, string $url): void
    {
        $this->expectException(\InvalidArgumentException::class);
        try {
            (new BrowserResourcePolicy('fixture.test', ['cdn.fixture.test']))->assertAllowed((new UrlNormalizer())->normalize($url), $type);
        } catch (CrawlFailure $exception) {
            throw new \InvalidArgumentException($exception->reason);
        }
    }

    public function test_binarny_font_pres_pinned_ip_a_zadne_retry(): void
    {
        $dns = $this->createStub(DnsResolver::class);
        $dns->method('resolve')->willReturn(['93.184.216.2']);
        $http = $this->createMock(HttpTransport::class);
        $body = "wOF2\x00\xff\x01";
        $http->expects($this->once())->method('request')->with($this->anything(), '93.184.216.2', $this->anything(), 'GET')->willReturn(new HttpResponse(200, ['content-type' => ['font/woff2']], $body, 100, 1, '93.184.216.2'));
        $fetcher = new SafePageFetcher(new UrlNormalizer(), new ProtectedDomainPolicy([]), $dns, new PublicIpPolicy(), $http, new FetchLimits(), new ServerBudget());
        $result = $fetcher->fetchResource((new UrlNormalizer())->normalize('https://fixture.test/font.woff2'), false, 'browser_font', browserPolicy: new BrowserResourcePolicy('fixture.test'));
        $this->assertNull($result->errorCode);
        $this->assertSame($body, $result->html);
        $this->assertSame($body, \App\Modules\Crawling\Data\FetchResult::fromWire($result->toWire())->html);
    }

    public function test_browser_redirect_je_jednohopovy_a_dalsi_cil_vyzaduje_novou_rezervaci(): void
    {
        $dns = $this->createMock(DnsResolver::class);
        $dns->expects($this->once())->method('resolve')->willReturn(['93.184.216.2']);
        $http = $this->createMock(HttpTransport::class);
        $http->expects($this->once())->method('request')->willReturn(new HttpResponse(302, ['location' => ['/final.css']], '', 100, 1, '93.184.216.2'));
        $fetcher = new SafePageFetcher(new UrlNormalizer(), new ProtectedDomainPolicy([]), $dns, new PublicIpPolicy(), $http, new FetchLimits(), new ServerBudget());
        $result = $fetcher->fetchResource((new UrlNormalizer())->normalize('https://fixture.test/style.css'), false, 'browser_stylesheet', browserPolicy: new BrowserResourcePolicy('fixture.test'));
        $this->assertSame(302, $result->httpStatus);
        $this->assertSame(['https://fixture.test/final.css'], $result->headers['location']);
        $this->assertCount(1, $result->redirects);
    }
}
