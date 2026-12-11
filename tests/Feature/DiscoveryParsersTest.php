<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Crawling\CrawlFailure;
use App\Modules\Crawling\Data\FetchResult;
use App\Modules\Crawling\Discovery\RobotsPolicy;
use App\Modules\Crawling\Discovery\SitemapParser;
use App\Modules\Security\RegistrableDomain;
use App\Modules\Security\UrlSafetyPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class DiscoveryParsersTest extends TestCase
{
    #[DataProvider('domains')]
    public function test_psl_icann_private_idn_wildcard_exception(string $host, string $expected): void
    {
        $this->assertSame($expected, app(RegistrableDomain::class)->resolve($host));
    }

    public static function domains(): array
    {
        return [
            ['WWW.ALLIMEDIA.CZ.', 'allimedia.cz'], ['a.example.co.uk', 'example.co.uk'],
            ['www.žluťoučký.cz', 'xn--luouk-uva4it5a4g.cz'],
            ['www.alice.github.io', 'alice.github.io'], ['www.bob.github.io', 'bob.github.io'],
            ['a.alice.blogspot.com', 'alice.blogspot.com'],
            ['a.b.ck', 'a.b.ck'], ['a.www.ck', 'www.ck'],
            ['www.city.kawasaki.jp', 'city.kawasaki.jp'], ['a.b.kawasaki.jp', 'a.b.kawasaki.jp'],
        ];
    }

    public function test_psl_nezname_suffixy_odmita(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        app(RegistrableDomain::class)->resolve('fixture.invalid');
    }

    public function test_psl_expiruje_i_v_jiz_nactenem_resolveru(): void
    {
        $clock = $this->pslClock();
        $resolver = new RegistrableDomain($clock);
        $clock->modify('+30 days');
        $this->assertSame('example.com', $resolver->resolve('www.example.com'));

        $clock->modify('+1 second');
        $this->expectException(\RuntimeException::class);
        $resolver->resolve('www.example.com');
    }

    public function test_psl_otisk_a_index_obsahuji_icann_i_private(): void
    {
        $path = resource_path('data/public_suffix_list.dat');
        $metadata = json_decode(file_get_contents(resource_path('data/psl.json')), true, 8, JSON_THROW_ON_ERROR);
        $this->assertSame('https://publicsuffix.org/list/public_suffix_list.dat', $metadata['source']);
        $this->assertSame($metadata['sha256'], hash_file('sha256', $path));

        $rules = \Pdp\Rules::fromPath($path);
        $this->assertTrue($rules->resolve('www.example.co.uk')->suffix()->isICANN());
        $this->assertTrue($rules->resolve('www.alice.github.io')->suffix()->isPrivate());
    }

    public function test_scope_relativni_url_fragmenty_a_idn(): void
    {
        $safety = app(UrlSafetyPolicy::class);
        $this->assertSame('https://example.com/kontakt', $safety->resolve('../kontakt#tym', 'https://example.com/a/b', 'example.com')->value);
        $this->assertSame('xn--luouk-uva4it5a4g.cz', $safety->resolve('/kontakt', 'https://žluťoučký.cz/', 'xn--luouk-uva4it5a4g.cz')->host);
    }

    #[DataProvider('unsafeReferences')]
    public function test_scope_a_pasti_jsou_odmitnute(string $reference): void
    {
        $this->expectException(\Throwable::class);
        app(UrlSafetyPolicy::class)->resolve($reference, 'https://example.com/', 'example.com');
    }

    public static function unsafeReferences(): array
    {
        return array_map(static fn ($url): array => [$url], [
            'https://www.example.com/', '//sub.example.com/', 'https://example.org/',
            '/?page=2', '/logout', '/admin/delete', '/calendar/2040/12', '/%61dmin/',
            '/%252e%252e/', '/a;b', '/report.pdf', 'javascript:alert(1)',
        ]);
    }

    private function robots(string $body, int $status = 200, ?string $error = null): array
    {
        return (new RobotsPolicy())->parse(new FetchResult('https://example.com/robots.txt', 'https://example.com/robots.txt', $status, [], html: $body, errorCode: $error), 'AllimediaWebAudit');
    }

    public function test_robots_skupiny_priorita_wildcard_konec_a_utf8(): void
    {
        $policy = $this->robots("User-agent: *\nDisallow: /\nUser-agent: AllimediaWebAudit\nDisallow: /private\nAllow: /private/open\nDisallow: /*.zip$\nDisallow: /žlutá\nSitemap: https://example.com/map.xml\nUser-agent: AllimediaWebAudit\nAllow: /private/open\nDisallow: /tie\nAllow: /tie\n");
        $robots = new RobotsPolicy();
        foreach (['/' => true, '/private' => false, '/private/open' => true, '/a.zip' => false, '/a.zip/extra' => true, '/tie' => true, '/%C5%BElut%C3%A1' => false] as $path => $allowed) {
            $this->assertSame($allowed, $robots->decide($policy, 'https://example.com'.$path)['allowed'], $path);
        }
        $this->assertSame(['https://example.com/map.xml'], $policy['sitemaps']);
        $emptyGroup = $this->robots("User-agent: AllimediaWebAudit\nDisallow:\nUser-agent: OtherBot\nDisallow: /\n");
        $this->assertTrue($robots->decide($emptyGroup, 'https://example.com/')['allowed']);
    }

    public function test_robots_chyby_se_nepovazuji_za_uspech(): void
    {
        $this->assertSame('unavailable', $this->robots('', 404)['state']);
        $this->assertSame('available', $this->robots("# Pouze komentář\n")['state']);
        $this->assertSame('unreachable', $this->robots('', 503)['state']);
        $this->assertSame('unreachable', $this->robots('', 429, 'http_error')['state']);
        $this->assertSame('invalid', $this->robots('<html>chyba</html>')['state']);
        $this->assertSame('invalid', $this->robots(str_repeat('a', 512001))['state']);
        $this->assertFalse((new RobotsPolicy())->decide($this->robots('', 503), 'https://example.com/')['allowed']);
    }

    public function test_sitemap_index_gzip_ceske_url_a_limit_po_segmentu(): void
    {
        $parser = new SitemapParser();
        $xml = '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>https://example.com/žluťoučký</loc></url></urlset>';
        $this->assertSame(['kind' => 'urlset', 'urls' => ['https://example.com/žluťoučký'], 'alternates' => []], $parser->parse($xml));
        $this->assertSame($parser->parse($xml), $parser->parse(gzencode($xml), true));
        $this->assertSame('sitemapindex', $parser->parse('<sitemapindex><sitemap><loc>https://example.com/map.xml.gz</loc></sitemap></sitemapindex>')['kind']);
        config(['audit_pipeline.max_discovered' => 1]);
        $this->assertCount(1, $parser->parse('<urlset><url><loc>/a</loc></url><url><loc>/b</loc></url></urlset>')['urls']);
    }

    #[DataProvider('unsafeXml')]
    public function test_sitemap_odmitne_xxe_dtd_chyby_a_bomby(string $body, bool $gzip): void
    {
        $this->expectException(CrawlFailure::class);
        (new SitemapParser())->parse($body, $gzip);
    }

    public static function unsafeXml(): array
    {
        return [
            ['<!DOCTYPE urlset [<!ENTITY x SYSTEM "file:///etc/passwd">]><urlset><url><loc>&x;</loc></url></urlset>', false],
            ['<!DOCTYPE urlset SYSTEM "http://127.0.0.1/a"><urlset/>', false],
            ["<\0u\0r\0l\0s\0e\0t\0/\0>", false], ['<urlset><url>', false],
            ['<html/>', false], [gzencode('<urlset>'.str_repeat(' ', 40000).'</urlset>'), true],
            [substr(gzencode('<urlset/>'), 0, -4), true], [gzencode('<urlset/>').gzencode('<urlset/>'), true],
        ];
    }
}
