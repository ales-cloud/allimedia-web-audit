<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Audit\Data\PageSnapshot;
use App\Modules\Audit\Enums\CheckGroup;
use App\Modules\Audit\Enums\CheckStatus as Status;
use App\Modules\Checks\Shared\HtmlFacts;
use App\Modules\Checks\Shared\RuleCatalog;
use App\Modules\Checks\Technical\TechnologyDetector;
use App\Modules\Crawling\CrawlFailure;
use App\Modules\Crawling\Data\FetchResult;
use App\Modules\Crawling\Discovery\HtmlDocument;
use App\Modules\Crawling\Network\ResponseObservations;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class PhaseFiveRulesTest extends TestCase
{
    #[DataProvider('rules')]
    public function test_nove_pravidlo_spravny_chybny_a_chybejici_vstup(string $id, Status $good, Status $bad, Status $empty): void
    {
        $rule = collect((new RuleCatalog())->all())->first(fn ($r) => $r->id() === $id);
        $this->assertNotNull($rule);
        foreach (['good' => $good, 'bad' => $bad, 'empty' => $empty] as $mode => $expected) {
            $page = $this->page($mode, $id);
            $result = $rule->evaluate($page);
            $this->assertSame($expected, $result->status, $id.':'.$mode);
            $this->assertNotEmpty($result->evidence);
            $this->assertSame('7.2.0', $result->rulesVersion);
            $this->assertSame($page->url, $result->url);
            if (in_array($expected, [Status::Unavailable, Status::NotApplicable], true)) {
                $this->assertNull($result->confidence);
            }
            $this->assertStringNotContainsString('OSOBNI_UDAJ', json_encode($result->evidence));
            $this->assertStringNotContainsString('127.0.0.1', json_encode($result->evidence));
        }
    }

    public static function rules(): array
    {
        return [
            ['transport.tls', Status::Pass, Status::Warning, Status::Unavailable],
            ['transport.dns', Status::Info, Status::Info, Status::Unavailable],
            ['security.hsts', Status::Pass, Status::Warning, Status::Unavailable],
            ['security.csp', Status::Info, Status::Warning, Status::Unavailable],
            ['security.framing', Status::Info, Status::Warning, Status::Unavailable],
            ['security.nosniff', Status::Pass, Status::Warning, Status::Unavailable],
            ['security.referrer', Status::Pass, Status::Warning, Status::Unavailable],
            ['security.permissions', Status::Info, Status::Warning, Status::Unavailable],
            ['security.cookies', Status::Info, Status::Warning, Status::Unavailable],
            ['document.favicon', Status::Pass, Status::Warning, Status::Info],
            ['document.charset', Status::Pass, Status::Warning, Status::Info],
            ['document.viewport', Status::Pass, Status::Warning, Status::Info],
            ['http.cache', Status::Info, Status::Warning, Status::Unavailable],
            ['http.compression', Status::Info, Status::Unavailable, Status::Unavailable],
            ['http.content_type', Status::Pass, Status::Warning, Status::Unavailable],
            ['http.scheme_consistency', Status::Pass, Status::Unavailable, Status::Unavailable],
            ['security.mixed_content', Status::Info, Status::Warning, Status::Info],
            ['seo.language', Status::Pass, Status::Warning, Status::Info],
            ['seo.short_content', Status::Info, Status::Warning, Status::Warning],
            ['seo.indexability', Status::Info, Status::Warning, Status::Info],
            ['metadata.social_consistency', Status::Pass, Status::Warning, Status::Unavailable],
            ['structured.jsonld_syntax', Status::Info, Status::Warning, Status::NotApplicable],
            ['structured.microdata', Status::Info, Status::Unavailable, Status::NotApplicable],
            ['structured.entities', Status::Info, Status::Warning, Status::NotApplicable],
            ['structured.properties', Status::Info, Status::Warning, Status::NotApplicable],
            ['structured.ids', Status::Info, Status::Warning, Status::NotApplicable],
            ['structured.references', Status::Info, Status::Warning, Status::NotApplicable],
            ['structured.same_as', Status::Info, Status::Warning, Status::NotApplicable],
            ['structured.urls', Status::Info, Status::Warning, Status::NotApplicable],
            ['structured.html_consistency', Status::Info, Status::Warning, Status::NotApplicable],
        ];
    }

    private function page(string $mode, string $id): PageSnapshot
    {
        if ($mode === 'empty') {
            return new PageSnapshot('https://example.com/', 200, [], '<html><body></body></html>');
        }
        $bad = $mode === 'bad';
        $headers = ['content-type' => [$bad ? 'application/json' : 'text/html; charset=utf-8'],
            'strict-transport-security' => [$bad ? 'max-age=0' : 'max-age=31536000; includeSubDomains'],
            'content-security-policy' => [$bad ? "default-src *; frame-ancestors *" : "default-src 'self'; frame-ancestors 'none'"],
            'x-content-type-options' => [$bad ? 'none' : 'nosniff'], 'referrer-policy' => [$bad ? 'unsafe-url' : 'strict-origin-when-cross-origin'],
            'permissions-policy' => [$bad ? 'bad' : 'camera=(), microphone=()'], 'cache-control' => [$bad ? 'public, private' : 'private, no-store']];
        $network = ResponseObservations::cookies([$bad ? 'OSOBNI_UDAJ=secret; SameSite=None' : 'OSOBNI_UDAJ=secret; Secure; HttpOnly; SameSite=Lax']);
        $network += ['tls_verified' => true, 'tls_not_before' => time() - 3600, 'tls_not_after' => time() + ($bad ? 86400 : 86400 * 90),
            'dns_ipv4' => 1, 'dns_ipv6' => $bad ? 0 : 1, 'identity_requested' => !$bad];
        $entity = ['@context' => 'https://schema.org', '@type' => 'WebPage', '@id' => '#page', 'name' => 'OSOBNI_UDAJ', 'url' => '/', 'inLanguage' => $bad ? 'en' : 'cs', 'sameAs' => 'https://example.org/'];
        if ($bad) {
            $entity['url'] = 'javascript:alert(1)';
            $entity['sameAs'] = 'file:///etc/passwd';
            if ($id === 'structured.entities') {
                $entity['@type'] = 123;
            }
            if ($id === 'structured.properties') {
                unset($entity['name']);
            }
            if ($id === 'structured.ids') {
                $entity['@id'] = 'file:///etc/passwd';
            }
            if ($id === 'structured.references') {
                $entity['publisher'] = ['@id' => 'javascript:alert(1)'];
            }
        }
        $json = $bad && $id === 'structured.jsonld_syntax' ? '{bad' : json_encode($entity, JSON_THROW_ON_ERROR);
        $html = '<html lang="'.($bad ? 'cs_CZ' : 'cs').'"><head><meta charset="'.($bad ? 'not-a-real-charset' : 'utf-8').'">'
            .'<meta name="viewport" content="'.($bad ? 'width=800,user-scalable=no' : 'width=device-width, initial-scale=1').'">'
            .'<link rel="icon" href="'.($bad ? 'javascript:alert(1)' : '/icon.webp').'">'
            .'<link rel="canonical" href="/"><meta property="og:url" content="'.($bad ? '/other' : 'https://example.com/').'">'
            .'<script type="application/ld+json">'.$json.'</script></head><body>'
            .($bad ? '<img src="http://127.0.0.1/secret"><meta name="robots" content="noindex">' : str_repeat('Obsah ', 110))
            .'<div itemscope itemtype="https://schema.org/Person" '.($bad && $id === 'structured.microdata' ? 'itemref="outside"' : '').'><span itemprop="name">OSOBNI_UDAJ</span></div></body></html>';
        if ($id === 'structured.html_consistency' && $bad) {
            $html = str_replace('lang="cs_CZ"', 'lang="cs"', $html);
        }
        return new PageSnapshot('https://example.com/', 200, $headers, $html, $bad ? [] : [['url' => 'http://example.com/', 'status' => 301, 'location' => 'https://example.com/']], network: $network);
    }

    public function test_oddeleni_skupin_a_kategorii_a_pravdivost_absence_hlavicek(): void
    {
        $rules = (new RuleCatalog())->all();
        $this->assertCount(30, self::rules());
        $this->assertCount(53, array_filter($rules, fn ($r) => $r->category()->value === 'technical'));
        $this->assertCount(54, array_filter($rules, fn ($r) => $r->category()->value === 'seo'));
        $page = new PageSnapshot('https://example.com/', 200, ['content-type' => ['text/html']], '<h1>Test</h1>', network: ResponseObservations::cookies([]));
        foreach ($rules as $rule) {
            if (str_starts_with($rule->id(), 'security.') && !in_array($rule->id(), ['security.cookies', 'security.mixed_content'], true)) {
                $this->assertSame(CheckGroup::Security, $rule->group());
                $this->assertSame(Status::Info, $rule->evaluate($page)->status);
            }
            if (str_starts_with($rule->id(), 'structured.')) {
                $this->assertSame(CheckGroup::StructuredData, $rule->group());
            }
        }
        $cookieRule = collect($rules)->first(fn ($r) => $r->id() === 'security.cookies');
        $this->assertSame(Status::NotApplicable, $cookieRule->evaluate($page)->status);
    }

    #[DataProvider('profiles')]
    public function test_vsech_12_typu_jsonld_i_microdata(string $type, array $properties): void
    {
        $entity = ['@context' => 'https://schema.org', '@type' => $type] + array_fill_keys($properties, 'Test');
        $html = '<script type="application/ld+json">'.json_encode($entity).'</script><div itemscope itemtype="https://schema.org/'.$type.'">';
        foreach ($properties as $property) {
            $html .= '<span itemprop="'.$property.'">Test</span>';
        }
        $html .= '</div>';
        $s = $this->structured($html);
        $this->assertSame(2, $s['supported_entities']);
        $this->assertSame(0, $s['missing_properties']);
        $this->assertFalse($s['limited']);
    }

    public static function profiles(): array
    {
        return [['Organization', ['name', 'url']], ['Person', ['name']], ['LocalBusiness', ['name', 'address']], ['WebSite', ['name', 'url']],
            ['WebPage', ['name', 'url']], ['Article', ['headline', 'author', 'datePublished']], ['BlogPosting', ['headline', 'author', 'datePublished']],
            ['Product', ['name']], ['Offer', ['price', 'priceCurrency']], ['Service', ['name', 'provider']], ['BreadcrumbList', ['itemListElement']], ['FAQPage', ['mainEntity']]];
    }

    public function test_graph_vztahy_opakovane_id_a_neznamy_typ_nejsou_chyba(): void
    {
        $s = $this->structured('<script type="application/ld+json">{"@context":"https://schema.org","@graph":[{"@type":"Organization","@id":"#org","name":"OSOBNI_UDAJ"},{"@id":"#org","url":"/"},{"@type":"Person","name":"Test","worksFor":{"@id":"#org"},"knows":{"@id":"#unknown"}},{"@type":"Museum","name":"Test"}]}</script>');
        $this->assertSame(1, $s['duplicate_ids']);
        $this->assertSame(0, $s['missing_properties']);
        $this->assertSame(1, $s['unresolved_local_refs']);
        $this->assertSame(1, $s['unknown_types']);
        $this->assertSame(0, $s['invalid_types']);
        $this->assertStringNotContainsString('OSOBNI_UDAJ', json_encode($s));
        $this->assertStringNotContainsString('#org', json_encode($s));
    }

    public function test_microdata_vnorene_vlastnictvi_a_strojove_hodnoty(): void
    {
        $s = $this->structured('<div itemscope itemtype="https://schema.org/Organization"><a itemprop="url" href="/">Web</a><div itemprop="founder" itemscope itemtype="https://schema.org/Person"><meta itemprop="name" content="Vnorene jmeno"></div></div>');
        $this->assertSame(2, $s['supported_entities']);
        $this->assertSame(1, $s['missing_properties']);
        $this->assertFalse($s['limited']);
    }

    #[DataProvider('untrustedStructured')]
    public function test_neduveryhodna_data_maji_limity_a_zadnou_externi_dereferenci(string $html, string $metric): void
    {
        $s = $this->structured($html);
        $this->assertTrue($s[$metric] > 0);
        foreach ($s as $value) {
            $this->assertTrue(is_int($value) || is_bool($value));
        }
    }

    public static function untrustedStructured(): array
    {
        return [
            ['<script type="application/ld+json">{"@context":"http://169.254.169.254/context","@type":"Person","name":"secret"}</script>', 'limited'],
            ['<script type="application/ld+json">{"@context":{"@import":"file:///etc/passwd"},"@type":"Person"}</script>', 'limited'],
            ['<script type="application/ld+json">'.str_repeat('[', 40).'0'.str_repeat(']', 40).'</script>', 'jsonld_limited'],
            ['<script type="application/ld+json">{"@context":"https://schema.org","@graph":'.json_encode(array_fill(0, 201, ['@type' => 'Person', 'name' => 'Test'])).'}</script>', 'limited'],
            ['<script type="application/ld+json">{"name":"'.str_repeat('x', 262144).'"}</script>', 'jsonld_limited'],
            [str_repeat('<script type="application/ld+json">{}</script>', 21), 'jsonld_limited'],
            ['<div itemscope itemtype="https://schema.org/Person" itemref="http://127.0.0.1"></div>', 'microdata_limited'],
            ['<div vocab="https://schema.org/" typeof="Person"></div>', 'rdfa_present'],
        ];
    }

    public function test_wire_pripousti_jen_typovane_agregace_a_ne_cookies(): void
    {
        $observation = ResponseObservations::cookies(['OSOBNI_UDAJ=secret; Secure; HttpOnly; SameSite=Lax', 'other=secret; SameSite=None']);
        $this->assertSame(2, $observation['cookies']);
        $this->assertSame(1, $observation['cookie_samesite_invalid']);
        $this->assertSame($observation, ResponseObservations::validate($observation));
        $this->assertStringNotContainsString('secret', json_encode($observation));
        foreach ([['name' => 'secret'], ['tls_verified' => 'true'], ['cookies' => -1], ['dns_ipv4' => []]] as $invalid) {
            try {
                ResponseObservations::validate($invalid);
                $this->fail('Nedůvěryhodný kontrakt byl přijat.');
            } catch (CrawlFailure $e) {
                $this->assertSame('invalid_worker_response', $e->reason);
            }
        }
        $wire = (new FetchResult('https://example.com/', 'https://example.com/', 200, ['set-cookie' => ['secret=value']]))->toWire();
        $this->expectException(CrawlFailure::class);
        FetchResult::fromWire($wire);
    }

    public function test_snimky_z_cache_zachovaji_transportni_dukazy_a_regrese_normalizace(): void
    {
        $page = $this->page('good', 'transport.tls');
        $facts = (new HtmlFacts())->get($page);
        $cached = new PageSnapshot($page->url, 200, [], '', $page->redirects, facts: $facts);
        foreach ((new RuleCatalog())->all() as $rule) {
            $this->assertEquals($rule->evaluate($page), $rule->evaluate($cached), $rule->id());
        }
        $f = (new HtmlFacts())->get(new PageSnapshot('https://example.com/', 200, ['x-robots-tag' => ['Googlebot: noindex']], '<link rel="canonical" href="">'));
        $this->assertTrue($f['effective_noindex']);
        $this->assertFalse($f['canonical_valid']);
    }

    #[DataProvider('technologies')]
    public function test_nove_pasivni_signatury_bez_domyslene_verze(string $html, array $headers, string $name): void
    {
        $found = (new TechnologyDetector())->detect((new HtmlDocument())->parse($html), $headers);
        $technology = collect($found)->firstWhere('name', $name);
        $this->assertNotNull($technology);
        $this->assertNotEmpty($technology['signature']);
        $this->assertGreaterThanOrEqual(0.8, $technology['confidence']);
        $this->assertNull($technology['version']);
    }

    public static function technologies(): array
    {
        return [['<meta name="generator" content="OpenCart">', [], 'OpenCart'], ['<h1>Test</h1>', ['x-powered-by' => ['Laravel']], 'Laravel'],
            ['<script src="/react.production.min.js"></script>', [], 'React'], ['<link rel="stylesheet" href="/bootstrap.min.css">', [], 'Bootstrap'],
            ['<script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4"></script>', [], 'Tailwind CSS'],
            ['<style>/*! tailwindcss v4.3.0 | MIT License */</style>', [], 'Tailwind CSS']];
    }

    public function test_bezne_tridy_text_a_cesty_nejsou_spolehliva_signatura(): void
    {
        $html = '<div class="flex container row btn">WordPress Drupal Joomla TYPO3 Magento OpenCart Laravel React Tailwind</div><link href="/tailwind.css"><script src="/opencart.js"></script>';
        $this->assertSame([], (new TechnologyDetector())->detect((new HtmlDocument())->parse($html), []));
    }

    private function structured(string $html): array
    {
        return (new HtmlFacts())->get(new PageSnapshot('https://example.com/', 200, [], $html))['structured'];
    }
}
