<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Audit\Data\PageSnapshot;
use App\Modules\Audit\Enums\CheckStatus;
use App\Modules\Checks\Shared\Hreflang;
use App\Modules\Checks\Shared\HtmlFacts;
use App\Modules\Checks\Shared\RuleCatalog;
use App\Modules\Checks\Technical\TechnologyDetector;
use App\Modules\Crawling\Discovery\HtmlDocument;
use App\Modules\Crawling\Discovery\SitemapParser;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class ExtendedAuditRulesTest extends TestCase
{
    public function test_katalog_ma_154_jedinecnych_verzovanych_kontrol(): void
    {
        $rules = (new RuleCatalog())->all();
        $this->assertCount(154, $rules);
        $this->assertCount(154, array_unique(array_map(fn ($r) => $r->id(), $rules)));
        foreach ($rules as $rule) {
            $result = $rule->evaluate(new PageSnapshot('https://example.com/', 200, [], '<h1>Test</h1>'));
            $this->assertSame('7.2.0', $result->rulesVersion);
            $this->assertNotEmpty($result->name);
            $this->assertNotEmpty($result->explanation);
            $this->assertNotEmpty($result->evidence);
        }
    }

    public function test_obrazky_metadata_a_anchor_fixture_maji_dukazy_ne_text_stranky(): void
    {
        $page = new PageSnapshot('https://example.com/', 200, ['server' => ['nginx/1.28']], file_get_contents(base_path('tests/Fixtures/audit-extended.html')));
        $facts = (new HtmlFacts())->get($page);
        $this->assertSame(1, $facts['missing_alt']);
        $this->assertSame(1, $facts['decorative']);
        $this->assertSame(1, $facts['suspicious_alt']);
        $this->assertSame(1, $facts['duplicate_alt']);
        $this->assertSame(2, $facts['empty_links']);
        $this->assertSame(1, $facts['duplicate_links']);
        $this->assertSame(1, $facts['empty_anchors']);
        $this->assertSame(1, $facts['generic_anchors']);
        $this->assertSame(2, count($facts['image_targets']));
        $this->assertGreaterThan(0, $facts['robots_conflicts']);
        $results = [];
        foreach ((new RuleCatalog())->all() as $rule) {
            $results[$rule->id()] = $rule->evaluate($page);
        }
        $this->assertSame(CheckStatus::Info, $results['links.duplicates']->status);
        foreach (['images.alt_missing', 'images.alt_suspicious', 'images.alt_duplicates', 'images.dimensions', 'links.empty', 'links.anchor', 'links.anchor_generic', 'metadata.robots_conflicts'] as $id) {
            $this->assertSame(CheckStatus::Warning, $results[$id]->status, $id);
            $this->assertNotNull($results[$id]->recommendation);
        }
        $this->assertSame(0.65, $results['images.alt_suspicious']->confidence);
        $this->assertSame(CheckStatus::Info, $results['images.alt_empty']->status);
        foreach (['metadata.og_title', 'metadata.og_description', 'metadata.og_image', 'metadata.og_url', 'metadata.twitter', 'hreflang.codes'] as $id) {
            $this->assertSame(CheckStatus::Pass, $results[$id]->status, $id);
        }
        $this->assertStringNotContainsString('Opakovany popis', json_encode(array_map(fn ($r) => $r->evidence, $results)));
        $this->assertSame(['WordPress', 'WooCommerce', 'Nginx', 'Yoast SEO'], array_column($facts['technologies'], 'name'));
        $this->assertSame('6.9.1', $facts['technologies'][0]['version']);
    }

    #[DataProvider('languageCodes')]
    public function test_hreflang_jazyky_regiony_skripty(string $code, bool $valid): void
    {
        $this->assertSame($valid, (new Hreflang())->valid($code));
    }

    public static function languageCodes(): array
    {
        return [['cs', true], ['cs-CZ', true], ['en-GB', true], ['EN-us', true], ['zh-Hant-TW', true], ['zh-Hans', true], ['sr-Latn', true], ['x-default', true],
            ['en-UK', false], ['zz', false], ['en-QQ', false], ['cs-CZE', false], ['eng', false], ['US', false], ['en-123', false], ['en-xxxx', false], ['en_US', false], ['', false]];
    }

    public function test_hreflang_nejednoznacne_a_nebezpecne_reference(): void
    {
        $page = new PageSnapshot('https://example.com/', 200, [], '<link rel="alternate" hreflang="en" href="/a"><link rel="alternate" hreflang="en" href="/b"><link rel="alternate" hreflang="zz" href="javascript:alert(1)"><link rel="alternate" hreflang="fr" href="https://outside.example.org/">');
        $f = (new HtmlFacts())->get($page);
        $this->assertSame(3, $f['hreflang_invalid']);
        $this->assertSame(1, $f['hreflang_duplicates']);
        $this->assertSame(1, $f['hreflang_conflicts']);
        $this->assertNull($f['alternates'][3]['url']);
        $this->assertNull($f['alternates'][2]['target']);
    }

    public function test_sitemap_hreflang_a_namespace_se_zachovaji_bez_xxe(): void
    {
        $xml = '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml" xmlns:evil="urn:evil"><url><xhtml:link rel="alternate" hreflang="en" href="https://example.com/en"/><loc>https://example.com/</loc><evil:loc>http://127.0.0.1/</evil:loc></url></urlset>';
        $parsed = (new SitemapParser())->parse($xml);
        $this->assertSame(['https://example.com/'], $parsed['urls']);
        $this->assertSame([['language' => 'en', 'href' => 'https://example.com/en']], $parsed['alternates']['https://example.com/']);
    }

    #[DataProvider('technologies')]
    public function test_pasivni_signatury_vice_ekosystemu(string $html, array $headers, string $expected): void
    {
        $detected = (new TechnologyDetector())->detect((new HtmlDocument())->parse($html), $headers);
        $this->assertContains($expected, array_column($detected, 'name'));
        foreach ($detected as $technology) {
            $this->assertGreaterThanOrEqual(0.8, $technology['confidence']);
            $this->assertNotEmpty($technology['source']);
        }
    }

    public static function technologies(): array
    {
        return [
            ['<meta name="generator" content="Drupal 11.1.0">', [], 'Drupal'],
            ['<meta name="generator" content="PrestaShop 9.0.1">', [], 'PrestaShop'],
            ['<script src="https://cdn.shopify.com/a.js"></script>', [], 'Shopify'],
            ['<script src="/_next/static/chunk.js"></script>', [], 'Next.js'],
            ['<script src="/_nuxt/chunk.js"></script>', [], 'Nuxt'],
            ['<html data-wf-site="test"></html>', [], 'Webflow'],
            ['<div ng-version="21"></div>', [], 'Angular'],
            ['<script src="/wp-content/plugins/elementor/assets/a.js"></script>', [], 'Elementor'],
            ['<script src="/wp-content/themes/bricks/a.js"></script>', [], 'Bricks'],
            ['<script src="https://consent.cookiebot.com/uc.js"></script>', [], 'Cookiebot'],
            ['<script src="https://www.googletagmanager.com/gtm.js?id=test"></script>', [], 'Google Tag Manager'],
            ['<script src="https://www.googletagmanager.com/gtag/js?id=test"></script>', [], 'Google Analytics'],
            ['<h1>Test</h1>', ['server' => ['Apache/2.4']], 'Apache'],
            ['<h1>Test</h1>', ['cf-ray' => ['never-persist-this']], 'Cloudflare'],
            ['<h1>Test</h1>', ['x-powered-by' => ['Nette Framework']], 'Nette'],
        ];
    }

    public function test_php_neprokazuje_framework_a_bezny_text_neni_signatura(): void
    {
        $detected = (new TechnologyDetector())->detect((new HtmlDocument())->parse('<p>WordPress Laravel Drupal</p><!-- WordPress 6.9 -->'), ['x-powered-by' => ['PHP/8.4']]);
        $this->assertSame(['PHP'], array_column($detected, 'name'));
        $this->assertNull($detected[0]['version']);
        $this->assertSame([], (new TechnologyDetector())->detect((new HtmlDocument())->parse('<h1>Neznamy web</h1>'), []));
    }

    public function test_neplatna_a_volitelna_metadata_nejsou_kriticka_chyba(): void
    {
        $bad = new PageSnapshot('https://example.com/', 200, ['x-robots-tag' => ['nofollow']], '<meta property="og:title" content="A"><meta property="og:title" content="B"><meta property="og:image" content="javascript:alert(1)"><meta property="og:url" content="file:///etc/passwd"><meta name="twitter:card" content="unknown"><meta name="robots" content="follow">');
        $empty = new PageSnapshot('https://example.com/', 200, [], '<h1>Test</h1>');
        foreach ((new RuleCatalog())->all() as $rule) {
            if (in_array($rule->id(), ['metadata.og_title', 'metadata.og_image', 'metadata.og_url', 'metadata.twitter', 'metadata.robots_conflicts'], true)) {
                $this->assertSame(CheckStatus::Warning, $rule->evaluate($bad)->status);
                $this->assertNotSame('critical', $rule->evaluate($bad)->severity->value);
            }
            if (in_array($rule->id(), ['metadata.og_title', 'metadata.og_description', 'metadata.og_image', 'metadata.og_url', 'metadata.twitter'], true)) {
                $this->assertSame(CheckStatus::Info, $rule->evaluate($empty)->status);
            }
        }
    }
}
