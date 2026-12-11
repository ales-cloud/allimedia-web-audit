<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Audit\Data\PageSnapshot;
use App\Modules\Audit\FixtureAudit;
use App\Modules\Checks\Shared\RuleCatalog;
use App\Modules\Reports\AI\AuditExport;
use App\Modules\Reports\ResultPresenter;
use App\Modules\Reports\VerificationCatalog;
use App\Modules\Reports\ReportDataBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class AuditTransparencyTest extends TestCase
{
    use RefreshDatabase;

    /** @param array<string, mixed> $evidence */
    private function row(string $rule = 'seo.title', string $status = 'pass', array $evidence = ['count' => 1]): \stdClass
    {
        return (object) ['rule_key' => $rule, 'rules_version' => '5.0.0', 'category' => 'seo', 'status' => $status,
            'severity' => 'low', 'confidence' => 1.0, 'evidence' => json_encode($evidence, JSON_THROW_ON_ERROR),
            'explanation' => 'Kontrola zdrojového HTML.', 'recommendation' => null, 'created_at' => '2026-10-09 08:00:00'];
    }

    public function test_vsech_154_pravidel_ma_zpetne_kompatibilni_transparentni_reprezentaci(): void
    {
        $page = new PageSnapshot('https://example.com/', 200, [], file_get_contents(base_path('tests/Fixtures/aeo.html')));
        foreach ((new RuleCatalog())->all() as $rule) {
            $result = $rule->evaluate($page);
            $row = $this->row($rule->id(), $result->status->value, $result->evidence);
            $row->category = $result->category->value;
            $row->rules_version = $result->rulesVersion;
            $row->confidence = $result->confidence;
            $row->severity = $result->severity->value;
            $row->explanation = $result->explanation;
            $row->recommendation = $result->recommendation;
            $dto = app(ResultPresenter::class)->present($row, $rule->name, 'fixture');
            $this->assertSame($result->status->value, $dto->status);
            $this->assertSame($result->rulesVersion, $dto->rulesVersion);
            foreach (['result', 'explanation', 'importance', 'method', 'recommendation', 'manualVerification'] as $field) {
                $this->assertNotSame('', $dto->$field, $rule->id().' / '.$field);
            }
            $this->assertCount(0, array_filter($dto->verification, fn ($tool) => $tool['url'] !== null));
            $this->assertLessThanOrEqual(60, count($dto->evidence));
        }
        Http::assertNothingSent();
    }

    public function test_sest_casti_skutecky_dukaz_a_escapovani_nebezpecneho_html(): void
    {
        $row = $this->row(evidence: ['count' => 2, 'authorization' => 'Bearer SECRET', 'html' => '<script>alert(1)</script>', 'token' => 'SECRET']);
        $row->explanation = '<script>alert(1)</script> https://example.com/?token=SECRET mail@example.test';
        $row->recommendation = '<img src=x onerror=alert(1)>';
        $dto = app(ResultPresenter::class)->present($row, 'Title', 'internal');
        $html = view('components.transparent-result', ['result' => $dto])->render();
        foreach (['Výsledek', 'Jednoduché vysvětlení', 'Proč to řešit', 'Důkaz / Jak jsme to zjistili', 'Nezávislé ověření', 'Doporučené řešení'] as $section) {
            $this->assertStringContainsString($section, $html);
        }
        $this->assertSame(['count' => 2], $dto->evidence);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        foreach (['<script>', '<img', 'SECRET', 'mail@example.test', '?token='] as $unsafe) {
            $this->assertStringNotContainsString($unsafe, $html);
        }
        $this->assertSame('2026-10-09 08:00:00', $dto->performedAt);
        $this->assertSame('5.0.0', $dto->rulesVersion);
    }

    public function test_neexistujici_dukaz_nema_vymysleny_snippet_ani_jistotu(): void
    {
        $row = $this->row(status: 'unavailable', evidence: []);
        unset($row->created_at);
        $dto = app(ResultPresenter::class)->present($row, 'Title', 'internal');
        $this->assertSame('Nelze ověřit', $dto->result);
        $this->assertSame([], $dto->evidence);
        $this->assertNull($dto->confidence);
        $this->assertNull($dto->performedAt);
        $this->assertStringContainsString('Technický důkaz není dostupný', $dto->evidenceUnavailable);
        $this->assertSame('Nejprve ručně ověřit', $dto->action);
    }

    public function test_llms_absence_a_blokace_trenovaciho_bota_nejsou_automaticky_problemy(): void
    {
        $dto = app(ResultPresenter::class)->present($this->row('aeo.llms.status', 'info', ['http_status' => 404, 'optional' => true]), 'llms.txt', 'public');
        $this->assertSame('info', $dto->status);
        $this->assertStringContainsString('Nejde o závadu ani bodovou sankci', $dto->result);
        $this->assertSame('Volitelná úprava', $dto->action);
        $this->assertNull($dto->evidenceUnavailable);
        $available = app(ResultPresenter::class)->present($this->row('aeo.llms.status', 'info', ['status' => 200, 'available' => true]), 'llms.txt', 'public');
        $this->assertStringContainsString('HTTP stav 200', $available->result);
        $this->assertSame(200, $available->evidence['status']);
        $bot = app(ResultPresenter::class)->present($this->row('aeo.robots.gptbot', 'info', ['observed' => true, 'allowed' => false]), 'GPTBot', 'public');
        $this->assertSame('info', $bot->status);
        $this->assertStringContainsString('blokování', $bot->result);
        $this->assertStringContainsString('odlišný účel', $bot->importance);
    }

    public function test_heuristika_uspesne_a_neprislusne_kontroly_jsou_odlisene(): void
    {
        $dto = app(ResultPresenter::class)->present($this->row('aeo.content.intro', 'info', ['count' => 1, 'heuristic' => true]), 'Úvod', 'fixture');
        $this->assertTrue($dto->heuristic);
        $this->assertTrue(app(ResultPresenter::class)->positiveSignal($dto));
        $this->assertStringContainsString('neprokazuje kvalitu', implode(' ', $dto->limitations));
        $this->assertSame('Zachovat doložené funkční nastavení', app(ResultPresenter::class)->present($this->row(), 'Title', 'fixture')->action);
        $na = app(ResultPresenter::class)->present($this->row('aeo.product.missing', 'not_applicable', ['products' => 0]), 'Produkt', 'fixture');
        $this->assertSame('Nevztahuje se', $na->result);
        $this->assertNull($na->confidence);
        $this->assertFalse(app(ResultPresenter::class)->positiveSignal($na));
    }

    public static function privateTargets(): array
    {
        return [['localhost'], ['example.test'], ['127.0.0.1'], ['169.254.169.254'], ['10.0.0.1'], ['[::1]'], ['[fd00::1]'], ['web.local'], ['app.internal'], ['redis'], ['bad.example.com/?token=SECRET']];
    }

    #[DataProvider('privateTargets')]
    public function test_interni_a_testovaci_cil_nema_externi_odkaz(string $host): void
    {
        $catalog = app(VerificationCatalog::class);
        $this->assertFalse($catalog->publicTarget($host, 'public'));
        foreach ($catalog->forRule('structured.syntax', false) as $tool) {
            $this->assertNull($tool['url']);
            $this->assertFalse($tool['prefill']);
        }
    }

    public function test_oficialni_odkazy_nepredavaji_cil_token_ani_citlive_parametry(): void
    {
        $catalog = app(VerificationCatalog::class);
        $this->assertTrue($catalog->publicTarget('example.com', 'public'));
        $this->assertFalse($catalog->publicTarget('example.com', 'internal'));
        $tools = $catalog->forRule('structured.jsonld', true);
        $this->assertCount(2, $tools);
        foreach ($tools as $tool) {
            $this->assertStringStartsWith('https://', $tool['url']);
            $this->assertStringNotContainsString('example.com', $tool['url']);
            $this->assertNull(parse_url($tool['url'], PHP_URL_QUERY));
            $this->assertFalse($tool['prefill']);
        }
        $dto = app(ResultPresenter::class)->present($this->row('structured.jsonld'), 'JSON-LD', 'public', publicTarget: true);
        $html = view('components.transparent-result', ['result' => $dto])->render();
        $this->assertStringContainsString('target="_blank" rel="noopener noreferrer"', $html);
        Http::assertNothingSent();
    }

    public static function badTools(): array
    {
        return [['javascript:alert(1)'], ['https://evil.example/'], ['https://secret@validator.schema.org/'], ['https://validator.schema.org/?token=secret'], ['https://validator.schema.org/#secret'], ['https://validator.schema.org:444/'], ['https://validator.schema.org/report/PRIVATE'], ['https://validator.schema.org/%3Ftoken=PRIVATE'], ["https://validator.schema.org/\nsecret"]];
    }

    #[DataProvider('badTools')]
    public function test_poskozena_konfigurace_nevytvori_nebezpecny_odkaz(string $url): void
    {
        config(['verification_tools.tools.schema.url' => $url]);
        $this->assertNull(app(VerificationCatalog::class)->forRule('structured.jsonld', true)[0]['url']);
    }

    public function test_export_obsahuje_transparentnost_a_vsechny_uspesne_kontroly_bez_dalsiho_crawlu(): void
    {
        Queue::fake();
        config(['public_reports.fixtures_enabled' => true]);
        $audit = app(FixtureAudit::class)->create(['seo', 'aeo'], hash('sha256', (string) Str::uuid()));
        while (app(FixtureAudit::class)->step($audit->id)) {
        }
        $audit = $audit->fresh();
        $parts = app(AuditExport::class)->parts($audit, ['seo', 'aeo'], 'complete');
        $records = [];
        foreach ($parts as $part) {
            $this->assertSame('3', $part['untrusted_audit_data']['schema_version']);
            $records = [...$records, ...$part['untrusted_audit_data']['checks']];
            $markdown = app(AuditExport::class)->markdown($part);
            foreach (['Jistota:', 'Proč to řešit:', 'Metoda:', 'Nezávislé ověření:', 'Řešení:', 'Omezení:'] as $text) {
                $this->assertStringContainsString($text, $markdown);
            }
        }
        $this->assertSame(DB::table('audit_checks')->where('audit_id', $audit->id)->where('status', 'pass')->count(), count(array_filter($records, fn ($row) => $row['status'] === 'pass')));
        $this->assertSame(0, $audit->requests_reserved);
        Http::assertNothingSent();
    }

    public function test_priorita_chyb_nezamenuje_info_s_neprovedenou_kontrolou(): void
    {
        $critical = $this->row(status: 'fail');
        $critical->severity = 'critical';
        $presenter = app(ResultPresenter::class);
        $this->assertLessThan($presenter->priority($this->row(status: 'info')), $presenter->priority($critical));
        $this->assertNotSame($presenter->priority($this->row(status: 'pass')), $presenter->priority($this->row(status: 'unavailable')));
    }

    public function test_nahled_ma_take_uspech_ale_nikdy_dukazy_nebo_treti_balicek(): void
    {
        Queue::fake();
        config(['public_reports.fixtures_enabled' => true]);
        $audit = app(FixtureAudit::class)->create(['technical', 'seo'], hash('sha256', (string) Str::uuid()));
        while (app(FixtureAudit::class)->step($audit->id)) {
        }
        $preview = app(ReportDataBuilder::class)->preview($audit->fresh());
        $this->assertLessThanOrEqual(3, count($preview->findings));
        $this->assertContains('pass', array_column($preview->findings, 'status'));
        $this->assertNotContains('aeo', $preview->summary->categories);
        foreach ($preview->findings as $finding) {
            $this->assertSame(['name', 'status', 'explanation', 'recommendation'], array_keys($finding));
        }
    }
}
