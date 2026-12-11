<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Reports\Scoring\ScoreCalculator;
use App\Modules\Reports\Scoring\ScoringPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class ScoringTest extends TestCase
{
    private function row(string $rule = 'seo.title', string $status = 'pass', string $page = 'p1', array $evidence = ['count' => 1], ?float $confidence = 1): \stdClass
    {
        return (object) ['id' => $rule.'-'.$page, 'rule_key' => $rule, 'status' => $status, 'severity' => 'medium', 'audit_page_id' => $page,
            'evidence' => json_encode($evidence, JSON_THROW_ON_ERROR), 'confidence' => $confidence];
    }

    private function calculate(array $rows, int $pages = 1): array
    {
        $method = config('scoring');
        $method['families']['seo'] = ['metadata' => ['seo.title' => 10, 'seo.h1' => 10]];
        $method['minimum_rules'] = 1;
        return app(ScoreCalculator::class)->calculate($rows, 'seo', $pages, $method);
    }

    public function test_determinismus_deduplicace_a_rodina_nezdvoji_sankci(): void
    {
        $rows = [$this->row(status: 'fail'), $this->row('seo.h1', 'fail')];
        $score = $this->calculate($rows);
        $this->assertSame(50.0, $score['value']);
        $this->assertSame(100.0, $score['coverage']);
        $this->assertSame($score, $this->calculate(array_reverse($rows)));
        $this->assertSame($score, $this->calculate([...$rows, ...$rows]));
        $this->assertSame(100.0, $this->calculate([$this->row()])['value']);
    }

    public function test_dotcene_stranky_jistota_a_odkaz_na_skutecnou_zavadu(): void
    {
        $rows = [$this->row(page: 'p0'), $this->row(status: 'fail', page: 'p1', confidence: 0.9)];
        $score = $this->calculate($rows, 2);
        $this->assertSame(77.5, $score['value']);
        $this->assertSame('seo.title-p1', $score['influences'][0]['check_id']);
        $this->assertSame(1, $score['influences'][0]['affected_pages']);
    }

    public static function exclusions(): array
    {
        return [['unavailable', ['count' => 1], 1, 'unavailable'], ['error', ['count' => 1], 1, 'error'], ['not_applicable', ['count' => 1], 1, 'not_applicable'],
            ['fail', [], 1, 'missing_evidence'], ['fail', ['heuristic' => true], 1, 'heuristic'], ['fail', ['optional' => true], 1, 'optional'],
            ['fail', ['count' => 1], null, 'low_confidence'], ['fail', ['count' => 1], 0.65, 'low_confidence'], ['fail', ['noindex' => true], 1, 'purpose_unknown']];
    }

    #[DataProvider('exclusions')]
    public function test_nepotvrzene_neprislusne_a_volitelne_nema_sankci(string $status, array $evidence, ?float $confidence, string $reason): void
    {
        $score = $this->calculate([$this->row(status: $status, evidence: $evidence, confidence: $confidence)]);
        $this->assertNull($score['value']);
        $this->assertContains($reason, $score['skipped']['seo.title']);
    }

    public function test_nedostatecny_vzorek_neni_vysoka_kvalita_a_llms_nema_vahu(): void
    {
        $score = $this->calculate([$this->row()], 3);
        $this->assertNull($score['value']);
        $this->assertSame(33.3, $score['coverage']);
        $this->assertSame($this->calculate([$this->row()])['value'], $this->calculate([$this->row(), $this->row('aeo.llms.status', 'fail', evidence:['status' => 404])])['value']);
        $this->assertSame('optional', app(ScoringPolicy::class)->reason($this->row('aeo.llms.status', 'fail', evidence:['status' => 404]), config('scoring')));
    }

    public function test_vsechny_vahy_jsou_soucasti_balicku_a_kladu_neznameho_cile_neverime(): void
    {
        foreach (config('scoring.families') as $package => $families) {
            foreach ($families as $weights) {
                $this->assertSame([], array_diff(array_keys($weights), app(\App\Modules\Audit\PackageCatalog::class)->ids([$package])));
                $this->assertGreaterThan(0, min($weights));
            }
        }
        $this->assertSame('missing_evidence', app(ScoringPolicy::class)->reason($this->row('links.target_status', 'info', evidence: ['count' => 0,'unverified_targets' => 0]), config('scoring')));
        $this->assertSame('missing_evidence', app(ScoringPolicy::class)->reason($this->row('links.known_broken', 'info', evidence: ['known_broken_links' => 0,'unverified_targets' => 0,'known_targets' => 0]), config('scoring')));
    }
}
