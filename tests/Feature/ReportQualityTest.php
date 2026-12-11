<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Audit\Audit;
use App\Modules\Audit\Data\PageSnapshot;
use App\Modules\Audit\FixtureAudit;
use App\Modules\Checks\Shared\RuleCatalog;
use App\Modules\Reports\AI\AuditExport;
use App\Modules\Reports\AI\ClientExport;
use App\Modules\Reports\Pdf\PdfDocument;
use App\Modules\Reports\ReportDataBuilder;
use App\Modules\Reports\ReportQuality;
use App\Modules\Reports\ReportReview;
use App\Modules\Reports\ReportReviews;
use App\Modules\Reports\ReportSnapshot;
use App\Modules\Reports\SafeReportUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class ReportQualityTest extends TestCase
{
    use RefreshDatabase;

    private function audit(): Audit
    {
        Queue::fake();
        config(['public_reports.fixtures_enabled' => true]);
        $audit = app(FixtureAudit::class)->create(['technical', 'seo'], hash('sha256', (string) Str::uuid()));
        while (app(FixtureAudit::class)->step($audit->id)) {
        }
        $audit = $audit->fresh();
        app(ReportDataBuilder::class)->full($audit);
        return $audit;
    }

    public function test_varianty_a_exporty_zachovaji_snapshot_a_vsechny_instance(): void
    {
        $audit = $this->audit();
        $before = app(ReportSnapshot::class)->hash($audit);
        $report = app(ReportDataBuilder::class)->full($audit);
        $quality = app(ReportQuality::class)->build($audit, $report);
        $client = app(PdfDocument::class)->html($audit, $audit->categories);
        $technical = app(PdfDocument::class)->html($audit, $audit->categories, 'technical');
        $this->assertStringContainsString('PRACOVNÍ NÁHLED', $client);
        $this->assertStringContainsString('Bodovací pokrytí způsobilých rodin', $client);
        $this->assertStringNotContainsString('Vyřazené kontroly:', $client);
        $this->assertSame($report->checks->count(), substr_count($technical, '<article id="check-'));
        $this->assertSame(count($quality['groups']), count(array_unique(array_column($quality['groups'], 'rule'))));
        $this->assertSame($report->checks->whereIn('status', ['unavailable', 'error'])->count(), array_sum($quality['unverified']));
        $parts = app(AuditExport::class)->parts($audit, $audit->categories, 'complete');
        $manifest = app(AuditExport::class)->manifest($parts);
        $ids = [];
        foreach ($parts as $i => $part) {
            $this->assertSame($manifest['parts'][$i]['markdown_sha256'], hash('sha256', app(AuditExport::class)->markdown($part)));
            $ids = [...$ids, ...array_column($part['untrusted_audit_data']['checks'], 'id')];
        }
        $this->assertCount($report->checks->count(), array_unique($ids));
        $this->assertSame($report->checks->count(), $manifest['results']);
        $zipBytes = app(\App\Modules\Reports\AI\TechnicalBundle::class)->bytes($audit, $audit->categories, 'complete');
        $file = tempnam(sys_get_temp_dir(), 'quality-zip-');
        try {
            file_put_contents($file, $zipBytes);
            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($file));
            $bundleManifest = json_decode($zip->getFromName('manifest.json'), true, 64, JSON_THROW_ON_ERROR);
            $this->assertSame($report->checks->count(), $bundleManifest['results']);
            foreach ($bundleManifest['files'] as $name => $entry) {
                $this->assertSame($entry['sha256'], hash('sha256', $zip->getFromName($name)));
            }
            $this->assertNotFalse($zip->getFromName('scoring-snapshots.json'));
            $zip->close();
        } finally {
            unlink($file);
        }
        $compact = app(ClientExport::class)->data($audit, $audit->categories);
        $this->assertCount(count($quality['groups']), $compact['findings']);
        $this->assertStringContainsString('UNTRUSTED_AUDIT_DATA', app(ClientExport::class)->markdown($compact));
        $this->assertSame($before, app(ReportSnapshot::class)->hash($audit));
        Http::assertNothingSent();
    }

    public function test_schvaleni_vylouceni_paginace_a_odmitnuti_ciziho_vlastnika(): void
    {
        $audit = $this->audit();
        $owner = User::factory()->create(['role' => 'owner', 'two_factor_secret' => encrypt('TEST'), 'two_factor_confirmed_at' => now()]);
        $audit->update(['user_id' => $owner->id]);
        $snapshot = app(ReportSnapshot::class)->hash($audit);
        $row = DB::table('audit_checks')->where('audit_id', $audit->id)->whereIn('status', ['warning', 'fail'])->first();
        $this->actingAs($owner)->withSession($this->mfaSession($owner))->get(route('admin.reports.review', [$audit, 'tab' => 'all']))->assertOk()
            ->assertSee('Příprava klientského reportu')->assertSee('Nejvýše 20 detailů');
        app(ReportReviews::class)->save($audit, ['snapshot_hash' => $snapshot, 'check_id' => $row->id, 'decision' => 'exclude',
            'reason' => 'Legitimní případ ověřený vlastníkem.', 'note' => '<script>neprovádět</script>', 'action' => 'save']);
        app(ReportReviews::class)->save($audit, ['snapshot_hash' => $snapshot, 'summary' => 'Odborné shrnutí vzorku s přiznanými omezeními a neověřenými oblastmi.', 'action' => 'approve']);
        $review = ReportReview::where('audit_id', $audit->id)->firstOrFail();
        $this->assertTrue(app(ReportReviews::class)->approved($audit, $review));
        $this->assertSame($snapshot, app(ReportSnapshot::class)->hash($audit));
        $technical = app(PdfDocument::class)->html($audit, $audit->categories, 'technical');
        $this->assertStringContainsString('Vyloučeno z klientského detailu', $technical);
        $this->assertStringNotContainsString('<script>', $technical);
        app(ReportReviews::class)->save($audit, ['snapshot_hash' => $snapshot, 'summary' => 'Nové odborné shrnutí po změně stanoviska recenzenta.', 'action' => 'save']);
        $this->assertFalse(app(ReportReviews::class)->approved($audit, $review->fresh()));
        $other = User::factory()->create(['role' => 'owner', 'two_factor_secret' => encrypt('OTHER'), 'two_factor_confirmed_at' => now()]);
        $this->actingAs($other)->withSession($this->mfaSession($other))->get(route('admin.reports.review', $audit))->assertNotFound();
    }

    #[DataProvider('urls')]
    public function test_url_redakce(string $input, string $expected, string $secret): void
    {
        $value = app(SafeReportUrl::class)->format($input);
        $this->assertStringContainsString($expected, $value);
        if ($secret !== '') {
            $this->assertStringNotContainsString($secret, $value);
        }
    }

    public static function urls(): array
    {
        return [['https://example.com/sluzby/nabijeni', '/sluzby/nabijeni', ''],
            ['https://example.com/verejne?token=SECRET#secret', '/verejne [query odstraněno]', 'SECRET'],
            ['https://example.com/reset/abcdef1234567890123456789012', 'cesta skryta', 'abcdef1234567890123456789012'],
            ['https://example.com/osoba%40example.com', 'cesta skryta', 'osoba'],
            ['https://127.0.0.1/private', 'URL skryta', '127.0.0.1'], ['file:///etc/passwd', 'URL skryta', '/etc/passwd']];
    }

    public function test_legitimni_navigace_kotvy_akordeon_css_a_vice_h1(): void
    {
        $html = '<title>Kontakt</title><h1>Část A</h1><h1>Část B</h1><nav><a href="/kontakt">Kontakt</a></nav><footer><a href="/kontakt">Kontakt</a></footer>'
            .'<a id="kotva"></a><a role="button" aria-controls="panel" href="#">Otevřít</a><img src="/a.png" alt="" role="presentation" style="width:100px;height:100px">'
            .'<h2><button aria-controls="odpoved">Jak nabíjet?</button></h2><section id="odpoved"><p>Podle doloženého návodu.</p></section>';
        $results = [];
        foreach ((new RuleCatalog())->all() as $rule) {
            $results[$rule->id()] = $rule->evaluate(new PageSnapshot('https://example.com/', 200, [], $html));
        }
        $this->assertCount(154, $results);
        foreach (['links.duplicates', 'seo.h1_count', 'seo.title_length'] as $id) {
            $this->assertSame('info', $results[$id]->status->value);
            $this->assertSame(0.65, $results[$id]->confidence);
        }
        $this->assertSame('pass', $results['links.empty']->status->value);
        $this->assertSame('pass', $results['images.dimensions']->status->value);
        $this->assertSame(0, $results['aeo.faq.empty']->evidence['count']);
        $js = new PageSnapshot('https://example.com/faq', 200, [], '<h1>FAQ</h1><h2>Jak nabíjet?</h2><section id="odpoved"></section><script>document.querySelector("#odpoved").textContent="Podle návodu";</script>');
        $faq = collect((new RuleCatalog())->all())->first(fn ($rule) => $rule->id() === 'aeo.faq.empty')->evaluate($js);
        $this->assertSame('warning', $faq->status->value);
        $this->assertTrue($faq->evidence['heuristic']);
        $this->assertSame(0.65, $faq->confidence);
    }
}
