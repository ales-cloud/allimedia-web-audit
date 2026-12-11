<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Audit\Data\PageSnapshot;
use App\Modules\Audit\Enums\CheckStatus;
use App\Modules\Audit\PackageCatalog;
use App\Modules\Checks\AEO\AiRobotsAnalysis;
use App\Modules\Checks\AEO\LlmsAnalysis;
use App\Modules\Checks\Shared\HtmlFacts;
use App\Modules\Checks\Shared\RuleCatalog;
use App\Modules\Crawling\Data\FetchResult;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class PhaseSixRulesTest extends TestCase
{
    private function snapshot(string $html): PageSnapshot
    {
        $page = new PageSnapshot('https://example.com/', 200, [], $html);
        $facts = (new HtmlFacts())->get($page);
        $robots = new FetchResult('https://example.com/robots.txt', 'https://example.com/robots.txt', 200, contentType: 'text/plain', html: "User-agent: *\nAllow: /\nUser-agent: GPTBot\nDisallow: /\n");
        $facts['ai_robots'] = (new AiRobotsAnalysis())->page((new AiRobotsAnalysis())->extract($robots), $page->url);
        $facts['llms'] = (new LlmsAnalysis())->extract(new FetchResult('https://example.com/llms.txt', 'https://example.com/llms.txt', 200, contentType: 'text/plain', html: "# Projekt\n\n> Popis projektu.\n\nZákladní přehled.\n\n## Dokumentace\n- [Kontakt](/kontakt)\n- [Pravidla](https://example.com/pravidla)\n"));
        return new PageSnapshot($page->url, 200, [], '', facts: $facts);
    }

    public static function rules(): array
    {
        $ids = [];
        foreach (['gptbot', 'oai_searchbot', 'chatgpt_user', 'claudebot', 'claude_searchbot', 'claude_user', 'perplexitybot', 'googlebot', 'bingbot', 'google_extended'] as $key) {
            $ids[] = 'aeo.robots.'.$key;
        }
        foreach (['status', 'structure', 'links', 'consistency'] as $key) {
            $ids[] = 'aeo.llms.'.$key;
        }
        foreach (['main', 'intro', 'questions', 'answers', 'definitions', 'lists', 'tables', 'contact', 'about', 'operator', 'author_profiles', 'sources', 'references', 'dates'] as $key) {
            $ids[] = 'aeo.content.'.$key;
        }
        foreach (['organization', 'person', 'author', 'publisher', 'dates', 'same_as', 'duplicates', 'conflicts', 'unresolved', 'isolated', 'contact_conflicts'] as $key) {
            $ids[] = 'aeo.entities.'.$key;
        }
        foreach (['questions', 'duplicates', 'empty'] as $key) {
            $ids[] = 'aeo.faq.'.$key;
        }
        foreach (['missing', 'gtin', 'reviews', 'conflicts', 'breadcrumbs'] as $key) {
            $ids[] = 'aeo.product.'.$key;
        }
        return array_combine($ids, array_map(static fn (string $id): array => [$id], $ids));
    }

    #[DataProvider('rules')]
    public function test_kazde_aeo_pravidlo_ma_fixture_dukaz_a_nezamenuje_chybejici_data(string $id): void
    {
        $rule = collect((new RuleCatalog())->all())->first(fn ($rule): bool => $rule->id() === $id);
        $positive = $rule->evaluate($this->snapshot(file_get_contents(base_path('tests/Fixtures/aeo.html'))));
        $this->assertSame(\App\Modules\Audit\Enums\CheckGroup::AEO, $rule->group());
        $this->assertSame(CheckStatus::Info, $positive->status, $id);
        $this->assertNotEmpty($positive->evidence);
        $this->assertSame('7.2.0', $positive->rulesVersion);
        $missing = $rule->evaluate(new PageSnapshot('https://example.com/', 200, [], '', facts: []));
        $this->assertSame(CheckStatus::Unavailable, $missing->status);
        $this->assertNull($missing->confidence);
        $this->assertSame(CheckStatus::NotApplicable, $rule->evaluate(new PageSnapshot('https://example.com/', 404, [], ''))->status);
    }

    public function test_balicky_sdili_pravidla_ale_unie_je_jedinecna(): void
    {
        $catalog = new PackageCatalog();
        $this->assertCount(53, $catalog->ids(['technical']));
        $this->assertCount(65, $catalog->ids(['seo']));
        $this->assertCount(62, $catalog->ids(['aeo']));
        $this->assertCount(107, $catalog->ids(['technical', 'seo']));
        $this->assertCount(154, $catalog->ids(['technical', 'seo', 'aeo']));
        $this->assertContains('structured.references', $catalog->ids(['seo']));
        $this->assertContains('structured.references', $catalog->ids(['aeo']));
        $this->assertContains('technical.sitemap', $catalog->ids(['aeo']));
        $this->assertContains('technical.canonical', $catalog->ids(['aeo']));
        config(['audit_packages.additional.technical' => ['aeo.content.main']]);
        $this->assertCount(54, $catalog->ids(['technical']));
        $this->assertCount(154, $catalog->ids(['technical', 'seo', 'aeo']));
    }

    public function test_ai_robot_ma_vlastni_skupinu_ucel_a_negarantuje_citaci(): void
    {
        $facts = $this->snapshot('<main><p>Obsah</p></main>')->facts;
        $this->assertFalse($facts['ai_robots']['gptbot']['allowed']);
        $this->assertTrue($facts['ai_robots']['oai_searchbot']['allowed']);
        $this->assertFalse(config('aeo_crawlers.agents.google_extended.http_crawler'));
        $this->assertSame('user', config('aeo_crawlers.agents.chatgpt_user.purpose'));
        $this->assertSame('search', config('aeo_crawlers.agents.claude_searchbot.purpose'));
        $this->assertSame('training', config('aeo_crawlers.agents.claudebot.purpose'));
        $missing = (new AiRobotsAnalysis())->extract(new FetchResult('https://example.com/robots.txt', 'https://example.com/robots.txt', 503));
        $this->assertFalse((new AiRobotsAnalysis())->page($missing, 'https://example.com/')['bingbot']['observed']);
    }

    public function test_llms_pouziva_markdown_parser_a_neoveruje_externi_odkazy(): void
    {
        $parser = new LlmsAnalysis();
        $result = $parser->extract(new FetchResult('https://example.com/llms.txt', 'https://example.com/llms.txt', 200, contentType: 'text/markdown', html: "# Test\n\nPopis.\n\n[Relativní](/a) [Absolutní](https://example.com/a) [Externí](https://external.example.org/) [Soubor](file:///etc/passwd)"));
        $this->assertSame(1, $result['duplicates']);
        $this->assertSame(1, $result['invalid_links']);
        $this->assertSame(1, $result['external_links']);
        $this->assertTrue($result['mime_valid']);
        $this->assertTrue($parser->extract(new FetchResult('https://example.com/llms.txt', 'https://example.com/llms.txt', 200, html: str_repeat('x', 131073)))['limited']);
        $facts = $this->snapshot('<p>Test</p>')->facts;
        $facts['llms'] = $parser->extract(new FetchResult('https://example.com/llms.txt', 'https://example.com/llms.txt', 404));
        $rule = collect((new RuleCatalog())->all())->first(fn ($r) => $r->id() === 'aeo.llms.status');
        $this->assertSame(CheckStatus::Info, $rule->evaluate(new PageSnapshot('https://example.com/', 200, [], '', facts: $facts))->status);
    }

    public function test_entity_graph_ma_opaque_uzly_a_vztahy_bez_osobnich_udaju(): void
    {
        $facts = $this->snapshot(file_get_contents(base_path('tests/Fixtures/aeo.html')))->facts;
        $graph = $facts['aeo_entities']['graph'];
        $this->assertGreaterThanOrEqual(10, count($graph['nodes']));
        $this->assertContains('author', array_column($graph['edges'], 'relation'));
        $this->assertContains('sameAs', array_column($graph['edges'], 'relation'));
        foreach (['fixture@example.test', 'Testovací autor', '+420123456789', 'Testovací organizace', 'https://external.example.org/profile'] as $private) {
            $this->assertStringNotContainsString($private, json_encode($facts, JSON_THROW_ON_ERROR));
        }
        $bad = $this->snapshot('<script type="application/ld+json">{"@context":"https://schema.org","@graph":[{"@type":"Organization","@id":"#org","name":"A","publisher":{"@id":"#missing"}},{"@type":"Organization","@id":"#org","name":"B"}]}</script>')->facts['aeo_entities'];
        $this->assertSame(1, $bad['duplicates']);
        $this->assertSame(1, $bad['conflicts']);
        $this->assertSame(1, $bad['unresolved']);
    }

    public function test_faq_empty_duplicates_a_produktova_neprislusnost_nejsou_fiktivni_skore(): void
    {
        $snapshot = $this->snapshot('<main><h2>Jak začít?</h2><h2>Jak začít?</h2></main>');
        $facts = $snapshot->facts;
        $this->assertSame(1, $facts['aeo_content']['faq_duplicates']);
        $this->assertSame(2, $facts['aeo_content']['faq_empty']);
        foreach ((new RuleCatalog())->all() as $rule) {
            if (str_starts_with($rule->id(), 'aeo.product.')) {
                $this->assertSame(CheckStatus::NotApplicable, $rule->evaluate($snapshot)->status);
            }
            if ($rule->id() === 'aeo.faq.empty') {
                $this->assertSame(CheckStatus::Warning, $rule->evaluate($snapshot)->status);
                $this->assertSame(0.65, $rule->evaluate($snapshot)->confidence);
            }
        }
    }

    public function test_llms_uvodni_popis_v_citatu_a_ne_text_sekce(): void
    {
        $parser = new LlmsAnalysis();
        foreach (["> Popis.\n\n## Odkazy\nText sekce." => 1, "## Odkazy\nText sekce." => 0] as $text => $expected) {
            $facts = $parser->extract(new FetchResult('https://example.com/llms.txt', 'https://example.com/llms.txt', 200, contentType: 'text/plain', html: "# Projekt\n\n".$text));
            $this->assertSame($expected, $facts['description']);
        }
    }

    public function test_produkt_a_kontakt_porovnavaji_html_a_ne_vlastni_json_ld(): void
    {
        $html = '<html><body><main><p>Jiný výrobek</p><span itemprop="price">200,00</span><span itemprop="priceCurrency">EUR</span><a href="mailto:other@example.test">Kontakt</a></main><script type="application/ld+json">{"@context":"https://schema.org","@graph":[{"@type":"Product","name":"Skrytý výrobek","offers":{"@type":"Offer","price":"100.00","priceCurrency":"CZK","availability":"https://schema.org/InStock"}},{"@type":"Organization","email":"private@example.test"}]}</script></body></html>';
        $snapshot = $this->snapshot($html);
        $facts = $snapshot->facts['aeo_entities'];
        $this->assertSame(3, $facts['product_comparisons']);
        $this->assertSame(3, $facts['product_conflicts']);
        $this->assertSame(1, $facts['contact_conflicts']);
        $this->assertGreaterThan(0, $facts['product_missing']);
        foreach (['aeo.product.conflicts', 'aeo.entities.contact_conflicts', 'aeo.product.missing'] as $id) {
            $rule = collect((new RuleCatalog())->all())->first(fn ($rule): bool => $rule->id() === $id);
            $this->assertSame(CheckStatus::Warning, $rule->evaluate($snapshot)->status);
        }
    }

    public function test_anglicke_obsahove_signaly_jsou_jen_heuristika(): void
    {
        $snapshot = $this->snapshot('<html lang="en"><body><main><p>Opening paragraph.</p><h2>What is a service?</h2><p>A service is a defined offering.</p><a href="/about-us">About us</a><a href="/contact">Contact</a><a href="/case-studies">Case studies</a></main></body></html>');
        $facts = $snapshot->facts['aeo_content'];
        $this->assertSame(1, $facts['questions']);
        $this->assertSame(1, $facts['answers']);
        $this->assertGreaterThan(0, $facts['about']);
        $this->assertGreaterThan(0, $facts['contact']);
        $this->assertTrue($facts['heuristic']);
    }
}
