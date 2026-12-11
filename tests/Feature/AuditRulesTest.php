<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Audit\Data\PageSnapshot;
use App\Modules\Audit\Enums\CheckStatus;
use App\Modules\Checks\Shared\RuleCatalog;
use Tests\TestCase;

final class AuditRulesTest extends TestCase
{
    public function test_kazde_pravidlo_ma_fixture_dukaz_verzi_a_primereny_stav(): void
    {
        $good = '<title>'.str_repeat('A', 35).'</title><meta name="description" content="'.str_repeat('B', 80).'"><link rel="canonical" href="/good"><h1>Hlavní nadpis</h1><h2>Část</h2><h3>Detail</h3><a href="/kontakt">Kontakt</a><a href="https://external.example.org/">Externí</a>';
        $page = new PageSnapshot('https://example.com/', 200, [], $good, [], 'available', 'available', ['known_broken_links' => 0, 'known_targets' => 0, 'unverified_targets' => 1]);
        $rules = array_slice((new RuleCatalog())->all(), 0, 20);
        $this->assertCount(20, $rules);
        $ids = [];
        foreach ($rules as $rule) {
            $result = $rule->evaluate($page);
            $ids[] = $result->ruleId;
            $this->assertNotEmpty($result->name);
            $this->assertNotEmpty($result->evidence);
            $this->assertSame('7.2.0', $result->rulesVersion);
            $this->assertSame($page->url, $result->url);
            $this->assertNotContains($result->status, [CheckStatus::Fail, CheckStatus::Warning, CheckStatus::Unavailable]);
            $this->assertStringNotContainsString('Hlavní nadpis', json_encode($result->evidence));
        }
        $this->assertCount(20, array_unique($ids));
        $bad = new PageSnapshot('http://example.com/', 200, [], '<meta name="robots" content="noindex"><h1></h1><h1>Druhý</h1><h3>Přeskok</h3><link rel="canonical" href="javascript:alert(1)">', [['status' => 302], ['status' => 301]], 'invalid', 'invalid');
        $results = [];
        foreach ($rules as $rule) {
            $results[$rule->id()] = $rule->evaluate($bad);
        }
        $this->assertSame(CheckStatus::Info, $results['seo.h1_count']->status);
        foreach (['seo.title', 'seo.description', 'seo.heading_hierarchy', 'seo.noindex', 'technical.https', 'technical.canonical', 'technical.redirect_chain'] as $id) {
            $this->assertSame(CheckStatus::Warning, $results[$id]->status, $id);
            $this->assertNotEmpty($results[$id]->recommendation);
        }
        $this->assertSame(CheckStatus::Unavailable, $results['technical.robots']->status);
        $this->assertSame(CheckStatus::Unavailable, $results['technical.sitemap']->status);
        $this->assertSame(CheckStatus::NotApplicable, $results['seo.title_length']->status);
        $error = new PageSnapshot('https://example.com/', 404, [], '<h1>Chyba</h1>');
        foreach ($rules as $rule) {
            $result = $rule->evaluate($error);
            if ($result->ruleId === 'technical.http_status') {
                $this->assertSame(CheckStatus::Fail, $result->status);
            }
            if (str_starts_with($result->ruleId, 'seo.')) {
                $this->assertSame(CheckStatus::NotApplicable, $result->status);
            }
        }
    }
}
