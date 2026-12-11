<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Audit\Audit;
use App\Modules\Audit\Data\PageSnapshot;
use App\Modules\Audit\FixtureAudit;
use App\Modules\Browser\BrowserObservation;
use App\Modules\Browser\BrowserResultStore;
use App\Modules\Checks\Shared\RuleCatalog;
use App\Modules\Checks\Technical\BrowserChecks;
use App\Modules\Crawling\CrawlFailure;
use App\Modules\Integrations\PageSpeed\DisabledPageSpeedProvider;
use App\Modules\Integrations\PageSpeed\PageSpeedResult;
use App\Modules\Reports\AI\AuditExport;
use App\Modules\Reports\ReportRetention;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class PhaseSevenBrowserTest extends TestCase
{
    use RefreshDatabase;

    public static function rules(): array
    {
        $ids = [...array_map(fn ($k) => 'browser.mobile.'.$k, array_keys(BrowserChecks::MOBILE)), ...array_map(fn ($k) => 'browser.axe.'.$k, array_keys(BrowserChecks::AXE)), 'browser.network', 'browser.performance'];
        return array_combine($ids, array_map(fn ($id) => [$id], $ids));
    }

    public function test_vypnuti_expirace_a_jeden_pokus_i_bez_vysledku(): void
    {
        $audit = $this->audit();
        $gate = app(\App\Modules\Browser\BrowserAttemptGate::class);
        $this->assertFalse($gate->reserve($audit));
        config(['browser_audit.enabled' => true]);
        $this->assertTrue($gate->reserve($audit));
        $this->assertFalse($gate->reserve($audit));
        $this->assertSame(1, $audit->fresh()->scope['browser_attempts']);
        $expired = $this->audit();
        $expired->update(['expires_at' => now()->subMinute()]);
        $this->assertFalse($gate->reserve($expired));
    }

    private function wire(): array
    {
        config(['browser_audit.viewports.desktop' => [1, 1]]);
        $measure = array_fill_keys(['overflow_px', 'offscreen', 'small_text', 'small_targets', 'oversized_images', 'overflowing_forms', 'sampled_elements', 'document_height'], 0);
        $measure['metrics'] = ['fcp_ms' => 12.0, 'lcp_ms' => null, 'cls' => 0, 'long_tasks' => 0];
        $measure += array_fill_keys(['tight_spacing', 'covered_targets', 'navigation_hidden', 'responsive_image_issues'], 0);
        $measure['navigation_total'] = 1;
        return ['schema' => 1, 'source' => 'chromium_snapshot', 'engine' => '156.0.8078.4', 'measured_at' => '2026-10-09T10:00:00.000Z',
            'sandbox' => ['verified' => true, 'namespace' => true, 'seccomp' => true], 'viewports' => [['key' => 'desktop', 'width' => 1, 'height' => 1,
                'measurement' => $measure, 'network' => ['requested' => 1, 'successful' => 1, 'blocked' => 0, 'script_errors' => 0],
                'accessibility' => ['version' => '4.11.0', 'violations' => [], 'incomplete' => [], 'passes' => array_merge(...array_values(BrowserChecks::AXE)), 'inapplicable' => []],
                'screenshot' => 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', 'full_screenshot' => null]]];
    }

    private function audit(): Audit
    {
        Queue::fake();
        config(['public_reports.fixtures_enabled' => true]);
        $audit = app(FixtureAudit::class)->create(['technical', 'seo'], hash('sha256', (string) Str::uuid()));
        app(FixtureAudit::class)->step($audit->id);
        return $audit->fresh();
    }

    public function test_zivy_wire_ma_skutecne_bajty_stav_a_bez_vymysleneho_ttfb(): void
    {
        $wire = $this->wire();
        $wire['source'] = 'chromium_live';
        $wire['viewports'][0]['render_state'] = 'complete';
        $wire['viewports'][0]['network'] += ['transferred_bytes' => 250, 'decoded_bytes' => 100];
        $wire['viewports'][0]['measurement']['metrics']['ttfb_ms'] = 30;
        $facts = BrowserObservation::fromWire($wire)->facts();
        $this->assertSame('brokered', $facts['conditions']['network']);
        $this->assertSame(250, $facts['viewports'][0]['network']['transferred_bytes']);
        $this->assertNull($facts['viewports'][0]['metrics']['ttfb_ms']);
        $this->assertSame('complete', $facts['viewports'][0]['render_state']);
    }

    public function test_pomaly_http_krok_a_blizky_deadline_neohrozi_klasicky_audit(): void
    {
        $audit = $this->audit();
        config(['browser_audit.enabled' => true]);
        $gate = app(\App\Modules\Browser\BrowserAttemptGate::class);
        $this->assertFalse($gate->reserve($audit, 21));
        $this->assertFalse($gate->reserve($audit, INF));
        $audit->update(['started_at' => now()->subSeconds(config('audit_pipeline.max_seconds') - 30)]);
        $this->assertFalse($gate->reserve($audit));
        $this->assertArrayNotHasKey('browser_attempts', $audit->fresh()->scope);
        $audit->update(['started_at' => now()]);
        $this->assertTrue($gate->reserve($audit, 1));
    }

    public function test_provozni_zivy_browser_zustava_vypnuty_pred_ipc(): void
    {
        $audit = $this->audit();
        $this->assertFalse(config('browser_audit.live_enabled'));
        $this->app->instance('env', 'local');
        try {
            app(\App\Modules\Browser\BrowserSnapshotClient::class)->renderLive($audit, 'https://example.com/');
            $this->fail('Vypnutý živý browser nesmí navázat IPC.');
        } catch (CrawlFailure $exception) {
            $this->assertSame('browser_live_disabled', $exception->reason);
        } finally {
            $this->app->instance('env', 'testing');
        }
    }

    public function test_blokovany_zdroj_nesmime_oznacit_za_uplny_render(): void
    {
        $wire = $this->wire();
        $wire['source'] = 'chromium_live';
        $wire['viewports'][0]['render_state'] = 'complete';
        $wire['viewports'][0]['network'] += ['transferred_bytes' => 250, 'decoded_bytes' => 100];
        $wire['viewports'][0]['network']['blocked'] = 1;
        $this->expectException(CrawlFailure::class);
        BrowserObservation::fromWire($wire);
    }

    public function test_stara_offline_data_neziskaji_falesnou_novou_geometrii(): void
    {
        $wire = $this->wire();
        unset($wire['viewports'][0]['measurement']['tight_spacing']);
        $rule = collect((new RuleCatalog())->all())->first(fn ($r) => $r->id() === 'browser.mobile.tight_spacing');
        $result = $rule->evaluate(new PageSnapshot('https://example.com/', 200, [], '', facts: ['browser' => BrowserObservation::fromWire($wire)->facts()]));
        $this->assertSame('unavailable', $result->status->value);
        $this->assertNull($result->confidence);
    }

    public function test_redakce_zachova_jen_whitelist_geometrie_a_wcag(): void
    {
        $redactor = app(\App\Modules\Reports\AI\ExportRedactor::class);
        $safe = $redactor->evidence(['source' => 'chromium_live', 'viewports' => [['viewport' => 'mobile', 'width' => 390, 'height' => 844,
            'cookie' => 'SECRET', 'findings' => [['wcag' => ['wcag143', '<script>'], 'elements' => [['element' => 'element-12', 'x' => 1.5, 'y' => 2, 'width' => 10, 'height' => 10, 'html' => 'person@example.test']]]]]]]);
        $this->assertSame(1.5, $safe['viewport_0_element_0_x']);
        $this->assertSame('wcag143', $safe['viewport_0_wcag_0_0']);
        $this->assertStringNotContainsString('SECRET', json_encode($safe));
        $this->assertStringNotContainsString('person@', json_encode($safe));
        $this->assertStringNotContainsString('<script>', json_encode($safe));
    }

    public function test_zivy_asset_uchova_stav_a_datum_pri_stare_retenci(): void
    {
        Storage::fake('local');
        $audit = $this->audit();
        $wire = $this->wire();
        $wire['source'] = 'chromium_live';
        $wire['viewports'][0]['render_state'] = 'partial';
        $wire['viewports'][0]['network'] += ['transferred_bytes' => 250, 'decoded_bytes' => 100];
        $wire['viewports'][0]['network']['blocked'] = 1;
        $page = DB::table('audit_pages')->where('audit_id', $audit->id)->first();
        app(BrowserResultStore::class)->save($audit, $page->id, BrowserObservation::fromWire($wire));
        $asset = DB::table('audit_assets')->where('audit_id', $audit->id)->first();
        $this->assertSame('partial', $asset->render_state);
        $this->assertNotNull($asset->captured_at);
        $this->assertSame($audit->expires_at->timestamp, \Carbon\CarbonImmutable::parse($asset->expires_at)->timestamp);
    }

    #[DataProvider('rules')]
    public function test_pravidlo_nevymysli_browser_bez_mereni_a_ma_skutecny_dukaz(string $id): void
    {
        $rule = collect((new RuleCatalog())->all())->first(fn ($r) => $r->id() === $id);
        $missing = $rule->evaluate(new PageSnapshot('https://example.com/', 200, [], '<h1>Test</h1>'));
        $this->assertSame('unavailable', $missing->status->value);
        $this->assertNull($missing->confidence);
        $wire = $this->wire();
        $observation = BrowserObservation::fromWire($wire);
        $result = $rule->evaluate(new PageSnapshot('https://example.com/', 200, [], '', facts: ['browser' => $observation->facts()]));
        $this->assertContains($result->status->value, ['pass', 'info']);
        $this->assertSame('chromium_snapshot', $result->evidence['source']);
        $this->assertTrue($result->evidence['subresources_blocked']);
        $this->assertSame('7.2.0', $result->rulesVersion);
        $this->assertSame('desktop', $result->evidence['viewports'][0]['viewport']);
    }

    public function test_neuplny_axe_vysledek_neni_pass_a_drobny_text_neni_fail(): void
    {
        $wire = $this->wire();
        $wire['viewports'][0]['measurement']['small_text'] = 5;
        $wire['viewports'][0]['accessibility']['passes'] = [];
        $wire['viewports'][0]['accessibility']['incomplete'] = [['id' => 'color-contrast', 'count' => 1]];
        $facts = ['browser' => BrowserObservation::fromWire($wire)->facts()];
        foreach ((new RuleCatalog())->all() as $rule) {
            if (!str_starts_with($rule->id(), 'browser.')) {
                continue;
            }
            $r = $rule->evaluate(new PageSnapshot('https://example.com/', 200, [], '', facts: $facts));
            if ($rule->id() === 'browser.axe.contrast') {
                $this->assertSame('unavailable', $r->status->value);
            }
            if ($rule->id() === 'browser.mobile.small_text') {
                $this->assertSame('info', $r->status->value);
                $this->assertSame(0.65, $r->confidence);
            }
        }
    }

    public function test_wire_rediguje_cizi_obsah_selektor_url_a_osobni_udaje(): void
    {
        $wire = $this->wire();
        $wire['cookie'] = 'SECRET';
        $wire['viewports'][0]['accessibility']['violations'] = [['id' => 'label', 'count' => 1, 'html' => '<input value="person@example.test">', 'selector' => '#secret']];
        $wire['viewports'][0]['measurement']['metrics']['inp_ms'] = 25;
        $data = BrowserObservation::fromWire($wire)->facts();
        foreach (['SECRET', 'person@example.test', '#secret', '<input', 'screenshot'] as $unsafe) {
            $this->assertStringNotContainsString($unsafe, json_encode($data));
        }
        $this->assertNull($data['viewports'][0]['metrics']['inp_ms']);
    }

    public static function invalidWire(): array
    {
        return [['sandbox'], ['image'], ['metric'], ['viewport'], ['engine'], ['axe']];
    }

    #[DataProvider('invalidWire')]
    public function test_poskozena_odpoved_workeru_je_odmitnuta(string $kind): void
    {
        $wire = $this->wire();
        match ($kind) {
            'sandbox' => $wire['sandbox']['seccomp'] = false,
            'image' => $wire['viewports'][0]['screenshot'] = base64_encode('<script>'),
            'metric' => $wire['viewports'][0]['measurement']['overflow_px'] = -1,
            'viewport' => $wire['viewports'][0]['width'] = 999,
            'engine' => $wire['engine'] = '<script>',
            'axe' => $wire['viewports'][0]['accessibility']['version'] = 'unknown',
        };
        $this->expectException(CrawlFailure::class);
        BrowserObservation::fromWire($wire);
    }

    public function test_snimky_jsou_privatni_idempotentni_autorizovane_a_expiruji(): void
    {
        Storage::fake('local');
        $audit = $this->audit();
        $pageId = DB::table('audit_pages')->where('audit_id', $audit->id)->value('id');
        $observation = BrowserObservation::fromWire($this->wire());
        $store = app(BrowserResultStore::class);
        $store->save($audit, $pageId, $observation);
        $store->save($audit, $pageId, $observation);
        $asset = DB::table('audit_assets')->where('audit_id', $audit->id)->first();
        $this->assertSame(1, DB::table('browser_sessions')->count());
        $this->assertSame(1, DB::table('audit_assets')->count());
        $this->get(route('admin.browser.asset', [$audit->id, $asset->id]))->assertRedirect(route('login'));
        $owner = User::factory()->create(['role' => 'owner', 'two_factor_secret' => encrypt('TEST'), 'two_factor_confirmed_at' => now()]);
        $audit->update(['user_id' => $owner->id]);
        $this->actingAs($owner)->get(route('admin.browser.asset', [$audit->id, $asset->id]))->assertRedirect(route('admin.security'));
        $this->withSession($this->mfaSession($owner))->get(route('admin.browser.asset', [$audit->id, $asset->id]))->assertOk()->assertHeader('Content-Type', 'image/png');
        $other = User::factory()->create(['role' => 'owner', 'two_factor_secret' => encrypt('OTHER'), 'two_factor_confirmed_at' => now()]);
        $this->actingAs($other)->withSession($this->mfaSession($other))->get(route('admin.browser.asset', [$audit->id, $asset->id]))->assertNotFound();
        $audit->update(['expires_at' => now()->subSecond()]);
        app(ReportRetention::class)->expire($audit);
        Storage::disk('local')->assertMissing($asset->private_key);
        $this->assertSame(0, DB::table('browser_sessions')->count());
        $this->assertSame(0, DB::table('audit_assets')->count());
    }

    public function test_cizi_stranka_a_terminalni_audit_nesmi_prijmout_dukaz(): void
    {
        $audit = $this->audit();
        $other = $this->audit();
        $pageId = DB::table('audit_pages')->where('audit_id', $other->id)->value('id');
        $this->expectException(CrawlFailure::class);
        app(BrowserResultStore::class)->save($audit, $pageId, BrowserObservation::fromWire($this->wire()));
    }

    public function test_export_pouzije_ulozene_podklady_ale_nikdy_binarni_snimky(): void
    {
        Storage::fake('local');
        $audit = $this->audit();
        $pageId = DB::table('audit_pages')->where('audit_id', $audit->id)->value('id');
        app(BrowserResultStore::class)->save($audit, $pageId, BrowserObservation::fromWire($this->wire()));
        while (app(FixtureAudit::class)->step($audit->id)) {
        }
        $audit->refresh();
        $parts = app(AuditExport::class)->parts($audit, ['technical'], 'technical');
        $this->assertCount(1, $parts[0]['untrusted_audit_data']['browser']);
        $this->assertCount(1, $parts[0]['untrusted_audit_data']['screenshots']);
        $text = json_encode($parts);
        foreach (['iVBOR', 'private_key', '/screenshots/', 'files'] as $private) {
            $this->assertStringNotContainsString($private, $text);
        }
        $seo = app(AuditExport::class)->parts($audit, ['seo'], 'seo');
        $this->assertSame([], $seo[0]['untrusted_audit_data']['browser']);
        $this->assertSame([], $seo[0]['untrusted_audit_data']['screenshots']);
        Http::assertNothingSent();
    }

    public function test_pagespeed_je_vypnuty_a_parser_nevymysli_field_data(): void
    {
        $result = PageSpeedResult::fromFixture(['lighthouseResult' => ['lighthouseVersion' => '13.0.0', 'audits' => ['first-contentful-paint' => ['numericValue' => 1000]]]], 'mobile');
        $this->assertSame(1000.0, $result->lab['first-contentful-paint']);
        $this->assertNull($result->lab['largest-contentful-paint']);
        $this->assertSame([], $result->field);
        $this->assertFalse(config('pagespeed.enabled'));
        $this->assertFalse(config('browser_audit.enabled'));
        config(['pagespeed.enabled' => true]);
        $this->expectException(CrawlFailure::class);
        (new DisabledPageSpeedProvider())->measure('https://example.com/', 'mobile');
    }
}
