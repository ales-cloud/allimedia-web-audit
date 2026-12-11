<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Audit\Audit;
use App\Modules\Audit\FixtureAudit;
use App\Modules\Reports\EntityGraph;
use App\Modules\Reports\Pdf\PdfDocument;
use App\Modules\Reports\Pdf\PdfRenderer;
use App\Modules\Reports\Pdf\PdfReport;
use App\Modules\Reports\Pdf\PdfTasks;
use App\Modules\Reports\ReportDataBuilder;
use App\Modules\Reports\Scoring\ScoreSnapshots;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Tests\TestCase;

final class PhaseEightTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Storage::fake('local');
        config(['public_reports.fixtures_enabled' => true, 'pdf_reports.enabled' => true, 'database.redis.cache.database' => 15,
            'cache.prefix' => 'phase8-test:'.Str::uuid().':']);
    }

    private function audit(array $packages = ['seo','aeo']): Audit
    {
        $audit = app(FixtureAudit::class)->create($packages, hash('sha256', (string) Str::uuid()));
        while (app(FixtureAudit::class)->step($audit->id)) {
        }
        return $audit->fresh();
    }

    private function owner(Audit $audit): User
    {
        $owner = User::factory()->create(['role' => 'owner','two_factor_secret' => encrypt('TEST'),'two_factor_confirmed_at' => now()]);
        $audit->update(['user_id' => $owner->id]);
        return $owner;
    }

    public function test_snapshot_se_nemeni_po_zmene_vah_a_treti_balicek_je_samostatny(): void
    {
        $audit = $this->audit();
        $snapshot = app(ScoreSnapshots::class)->forAudit($audit);
        $this->assertCount(2, $snapshot);
        config(['scoring.version' => '9.0.0','scoring.families.seo.metadata' => ['seo.title' => 100]]);
        $this->assertSame($snapshot, app(ScoreSnapshots::class)->forAudit($audit));
        $audit->update(['categories' => ['seo','aeo','technical']]);
        $expanded = app(ScoreSnapshots::class)->forAudit($audit);
        $this->assertSame($snapshot['seo'], $expanded['seo']);
        $this->assertSame('9.0.0', $expanded['technical']['version']);
        $this->assertNull($expanded['technical']['value']);
        $this->assertSame('mixed', $audit->fresh()->score_version);
    }

    public function test_preview_nevytvori_skore_ani_export_a_plny_report_ukaze_uspechy(): void
    {
        $audit = $this->audit();
        app(ReportDataBuilder::class)->preview($audit);
        $this->assertSame(0, DB::table('audit_scores')->count());
        $owner = $this->owner($audit);
        $this->actingAs($owner)->withSession($this->mfaSession($owner))->get(route('admin.reports.show', $audit))->assertOk()
            ->assertSee('Jak jsme skóre vypočítali')->assertSee('Co funguje dobře')->assertSee('Doporučený plán úprav')->assertSee('PDF report');
        $this->assertSame(2, DB::table('audit_scores')->count());
        Http::assertNothingSent();
    }

    public function test_graf_neinterpretuje_html_nazvy_a_ma_neexistujici_reference_a_limity(): void
    {
        $a = str_repeat('a', 64);
        $b = str_repeat('b', 64);
        $c = str_repeat('c', 64);
        $graph = app(EntityGraph::class)->sanitize(['nodes' => [['id' => $a,'types' => ['Organization'],'name' => '<script>SECRET</script>','conflict' => true],['id' => $b,'types' => ['Person']]],
            'edges' => [['source' => $a,'target' => $c,'relation' => 'author','local' => true]]], 1, 1);
        $this->assertCount(3, $graph['nodes']);
        $this->assertTrue($graph['nodes'][0]['conflict']);
        $this->assertTrue($graph['nodes'][1]['isolated']);
        $this->assertFalse($graph['nodes'][2]['declared']);
        $html = view('components.entity-graph', ['graph' => ['pages' => [$graph]]])->render();
        $this->assertStringNotContainsString('SECRET', $html);
        $this->assertStringContainsString('Textový přehled', $html);
        $this->assertCount(0, app(EntityGraph::class)->sanitize(['nodes' => 'broken','edges' => null], 1)['nodes']);
        $nodes = array_map(fn ($i) => ['id' => hash('sha256', (string)$i),'types' => ['WebPage']], range(1, 250));
        $large = app(EntityGraph::class)->sanitize(['nodes' => $nodes], 1);
        $this->assertCount(200, $large['nodes']);
        $this->assertTrue($large['limited']);
    }

    public function test_pdf_podklady_shoduji_skore_a_sest_casti_bez_site_a_javascriptu(): void
    {
        $audit = $this->audit();
        $owner = $this->owner($audit);
        $html = app(PdfDocument::class)->html($audit, ['seo']);
        foreach (['Plus Jakarta Sans','Inter','#B1D235','#95B11F','data:image/webp;base64,','Co funguje dobře','Výsledek','Jednoduché vysvětlení','Důkaz:','Nezávislé ověření','doporučené řešení'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('aeo.llms', $html);
        $this->assertStringNotContainsString('src="http', $html);
        $this->assertStringNotContainsString($owner->email, $html);
        $report = app(ReportDataBuilder::class)->full($audit);
        $this->assertStringContainsString($report->scores['seo']['version'], $html);
        Http::assertNothingSent();
    }

    public function test_pdf_jedna_uloha_jedna_fronta_a_opozdene_doruceni_neprepisuje_stav(): void
    {
        $audit = $this->audit();
        $tasks = app(PdfTasks::class);
        $task = $tasks->enqueue($audit, ['seo']);
        $this->assertSame($task->id, $tasks->enqueue($audit, ['seo'])->id);
        $this->assertSame('reports', (new \App\Jobs\PdfReportJob($task->id))->queue);
        $claimed = $tasks->claim($task->id, $task->queue_token);
        $this->assertNotNull($claimed);
        $this->assertNull($tasks->claim($task->id, $task->queue_token));
        $tasks->fail($task->id, 'test', (string)Str::uuid());
        $this->assertSame('running', $task->fresh()->status);
        $claimed->update(['started_at' => now()->subSeconds(65)]);
        Storage::disk('local')->put($tasks->key($claimed), 'partial');
        $tasks->recover();
        $this->assertSame('failed', $task->fresh()->status);
        $this->assertFalse(Storage::disk('local')->exists($tasks->key($claimed)));
        $this->expectException(\App\Modules\Crawling\CrawlFailure::class);
        $tasks->guard($claimed);
    }

    public function test_opakovany_pdf_renderer_neodstrani_jiz_dokonceny_soubor(): void
    {
        $audit = $this->audit();
        $tasks = app(PdfTasks::class);
        $queued = $tasks->enqueue($audit, ['seo']);
        $task = $tasks->claim($queued->id, $queued->queue_token);
        $this->app->instance(PdfRenderer::class, new class () implements PdfRenderer {
            public function render(string $html, string $id, string $fence, \Closure $guard): array
            {
                return ['bytes' => '%PDF-test', 'tool_version' => '156.0.8078.4', 'methodology' => '8.0.0'];
            }
        });
        $tasks->run($task);
        $tasks->run($task);
        $this->assertSame('completed', $task->fresh()->status);
        $this->assertSame('%PDF-test', Storage::disk('local')->get($tasks->key($task)));
        $this->assertSame(1, DB::table('audit_assets')->count());
    }

    public function test_pdf_selhani_uklidi_a_expirace_behem_rendereru_neulozi_artifact(): void
    {
        $audit = $this->audit();
        $tasks = app(PdfTasks::class);
        $queued = $tasks->enqueue($audit, ['seo']);
        $task = $tasks->claim($queued->id, $queued->queue_token);
        $this->app->instance(PdfRenderer::class, new class ($audit) implements PdfRenderer {
            public function __construct(private Audit $audit)
            {
            }
            public function render(string $html, string $id, string $fence, \Closure $guard): array
            {
                $this->audit->update(['expires_at' => now()->subSecond()]);
                return ['bytes' => '%PDF-test','tool_version' => '156.0.8078.4','methodology' => '8.0.0'];
            }
        });
        $tasks->run($task);
        $this->assertSame('failed', $task->fresh()->status);
        $this->assertSame(0, DB::table('audit_assets')->count());
        $this->assertSame([], Storage::disk('local')->files('audits/'.$audit->id));
    }

    public function test_pdf_download_vyzaduje_vlastnika_mfa_podpis_a_retenci(): void
    {
        $audit = $this->audit();
        $owner = $this->owner($audit);
        $this->get(route('admin.pdf.show', $audit))->assertRedirect(route('login'));
        $this->actingAs($owner)->get(route('admin.pdf.show', $audit))->assertRedirect(route('admin.security'));
        $this->withSession($this->mfaSession($owner))->post(route('admin.pdf.store', $audit), ['packages' => ['seo']])->assertRedirect();
        $queued = PdfReport::firstOrFail();
        $task = app(PdfTasks::class)->claim($queued->id, $queued->queue_token);
        $key = app(PdfTasks::class)->key($task);
        Storage::disk('local')->put($key, '%PDF-test');
        $id = (string)Str::uuid();
        DB::table('audit_assets')->insert(['id' => $id,'audit_id' => $audit->id,'type' => 'pdf','private_key' => $key,'mime' => 'application/pdf','size' => 9,'expires_at' => $audit->expires_at,'created_at' => now(),'updated_at' => now()]);
        $task->update(['status' => 'completed','asset_id' => $id,'finished_at' => now()]);
        $unsigned = route('admin.pdf.download', [$audit->id,$task->id]);
        $this->get($unsigned)->assertForbidden();
        $signed = URL::temporarySignedRoute('admin.pdf.download', now()->addMinutes(5), ['audit' => $audit->id,'pdf' => $task->id]);
        $this->get($signed)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $other = User::factory()->create(['role' => 'owner','two_factor_secret' => encrypt('OTHER'),'two_factor_confirmed_at' => now()]);
        $this->actingAs($other)->withSession($this->mfaSession($other))->get($signed)->assertNotFound();
        $this->actingAs($owner)->withSession($this->mfaSession($owner));
        $audit->update(['expires_at' => now()->subSecond()]);
        $this->get($signed)->assertGone();
        app(\App\Modules\Reports\ReportRetention::class)->expire($audit);
        $this->assertFalse(Storage::disk('local')->exists($key));
        $this->assertNull($task->fresh()->asset_id);
    }

    public function test_monitoring_je_pouze_pro_mfa_vlastnika_a_bez_tajemstvi(): void
    {
        $audit = $this->audit();
        $owner = $this->owner($audit);
        config(['pdf_reports.enabled' => false,'browser_audit.enabled' => false]);
        $this->get(route('admin.operations'))->assertRedirect(route('login'));
        $this->actingAs($owner)->get(route('admin.operations'))->assertRedirect(route('admin.security'));
        $this->withSession($this->mfaSession($owner))->get(route('admin.operations'))->assertOk()->assertSee('Provozní monitoring')
            ->assertSee('Aktuální heartbeat není doložen')->assertDontSee(config('app.key'))->assertDontSee('DB_PASSWORD')->assertDontSee($owner->email);
        Cache::store('redis')->put('scheduler:heartbeat', time(), 10);
        $this->assertSame('Aktuální heartbeat', app(\App\Modules\Admin\Operations::class)->snapshot($owner->id)['services']['Plánovač']);
        Cache::store('redis')->put('scheduler:heartbeat', time() + 3600, 10);
        $this->assertSame('Aktuální heartbeat není doložen', app(\App\Modules\Admin\Operations::class)->snapshot($owner->id)['services']['Plánovač']);
        Cache::store('redis')->forget('scheduler:heartbeat');
    }
}
