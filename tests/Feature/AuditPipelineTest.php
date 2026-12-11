<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\AuditStep;
use App\Models\User;
use App\Modules\Audit\Audit;
use App\Modules\Audit\AuditLifecycle;
use App\Modules\Audit\AuditQuota;
use App\Modules\Audit\AuditRunner;
use App\Modules\Crawling\CrawlFailure;
use App\Modules\Crawling\Data\FetchResult;
use App\Modules\Crawling\ResourceFetcher;
use App\Modules\Security\NormalizedUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\TestCase;

final class AuditPipelineTest extends TestCase
{
    use RefreshDatabase;

    private string $prefix;
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->prefix = 'test-audit:'.Str::uuid().':';
        config(['database.redis.default.database' => 15, 'database.redis.cache.database' => 15, 'cache.prefix' => $this->prefix,
            'audit_pipeline.quota_prefix' => $this->prefix, 'crawler.enabled' => true, 'audit_pipeline.enabled' => true]);
        Redis::purge('default');
        Redis::purge('cache');
        Queue::fake();
        $this->owner = User::factory()->create(['role' => 'owner', 'two_factor_secret' => encrypt('fixture-secret'), 'two_factor_confirmed_at' => now()]);
    }

    protected function tearDown(): void
    {
        foreach (Audit::whereNotNull('registered_domain')->get() as $audit) {
            app(AuditQuota::class)->release($audit);
        }
        // Mažeme pouze náhodný jmenný prostor tohoto testu, nikdy celý Redis.
        $redis = Redis::connection();
        $client = $redis->client();
        foreach ($client->keys($this->prefix.'*') as $key) {
            $prefix = config('database.redis.options.prefix');
            $client->del(str_starts_with($key, $prefix) ? substr($key, strlen($prefix)) : $key);
        }
        parent::tearDown();
    }

    private function createAudit(string $url = 'https://example.com/'): Audit
    {
        return app(AuditLifecycle::class)->create($this->owner, $url, ['technical', 'seo']);
    }

    private function fixtures(?\Closure $afterFetch = null): void
    {
        $mock = $this->createStub(ResourceFetcher::class);
        $mock->method('fetch')->willReturnCallback(function (NormalizedUrl $url, string $kind, string $host, \Closure $permit) use ($afterFetch): FetchResult {
            $permit(['url' => $url->value, 'ip' => '93.184.216.2', 'bytes' => 4096]);
            $path = parse_url($url->value, PHP_URL_PATH);
            $html = match ($path) {
                '/robots.txt' => "User-agent: *\nDisallow: /private\n",
                '/sitemap.xml' => '<urlset><url><loc>https://example.com/kontakt</loc></url><url><loc>https://example.com/missing</loc></url></urlset>',
                '/' => '<title>Kontrolovaný testovací web pro audit</title><h1>Ukázka</h1><a href="/kontakt#tym">Kontakt</a><a href="/kontakt">Stejný</a><a href="/missing">Chyba</a><a href="/private">Soukromé</a><a href="/?token=TAJEMSTVI">Citlivý</a><a href="https://www.example.com/">Mimo scope</a><script>TAJEMSTVI</script>',
                default => '<h1>Test</h1>',
            };
            $afterFetch?->__invoke();
            return new FetchResult($url->value, $url->value, $path === '/missing' ? 404 : 200, [], html: $html);
        });
        $this->app->instance(ResourceFetcher::class, $mock);
    }

    private function complete(Audit $audit): void
    {
        $runner = app(AuditRunner::class);
        for ($step = 0; $step < 15 && $runner->step($audit->id); $step++) {
        }
        $audit->refresh();
    }

    public function test_selhana_dns_u_robots_zachova_skutecny_duvod_a_fazi(): void
    {
        $fetcher = $this->createStub(ResourceFetcher::class);
        $fetcher->method('fetch')->willReturn(new FetchResult('https://example.com/robots.txt', 'https://example.com/robots.txt', errorCode: 'dns_failed'));
        $this->app->instance(ResourceFetcher::class, $fetcher);
        $audit = $this->createAudit();
        $this->assertFalse(app(AuditRunner::class)->step($audit->id));
        $audit->refresh();
        $this->assertSame('failed', $audit->status);
        $this->assertSame('robots', $audit->stage);
        $this->assertSame('dns_failed', $audit->error_code);
        $this->assertSame('Doménu se nepodařilo bezpečně přeložit na IP adresu (DNS)', \App\Modules\Reports\ReportVocabulary::reason($audit->error_code));
        $this->assertSame(0, $audit->pages_processed);
        $this->assertDatabaseHas('audit_jobs', ['audit_id' => $audit->id, 'type' => 'robots', 'status' => 'failed', 'error_code' => 'dns_failed']);
    }

    public function test_cely_proces_deduplikace_idempotence_soukromi_a_report(): void
    {
        $this->fixtures();
        $audit = $this->createAudit();
        Queue::assertPushed(AuditStep::class);
        $this->complete($audit);
        $this->assertSame('completed', $audit->status);
        $this->assertSame(3, $audit->pages_processed);
        $this->assertSame(5, $audit->requests_reserved);
        $this->assertDatabaseCount('audit_checks', 321);
        $this->assertDatabaseHas('audit_discovered_urls', ['audit_id' => $audit->id, 'status' => 'skipped', 'reason' => 'robots_disallow']);
        $this->assertFalse(app(AuditRunner::class)->step($audit->id));
        $this->assertDatabaseCount('audit_checks', 321);
        $raw = json_encode(DB::table('audit_checks')->get());
        $this->assertStringNotContainsString('TAJEMSTVI', $raw);
        $this->assertStringNotContainsString('<h1>', $raw);
        $this->assertStringNotContainsString('https://example.com', DB::table('audits')->value('normalized_url'));
        $broken = DB::table('audit_checks')->where('rule_key', 'links.known_broken')->get();
        $this->assertSame([0, 0, 1], $broken->map(fn ($row) => json_decode($row->evidence, true)['known_broken_links'])->sort()->values()->all());
        $token = $audit->report_token;
        $this->get('/report/'.$token)->assertRedirect('/login');
        $this->actingAs($this->owner)->get('/report/'.$token)->assertRedirect('/admin/security');
        $this->withSession($this->mfaSession($this->owner))->get('/report/'.$token)->assertOk()
            ->assertSee('example.com')->assertSee('Zpracované stránky')->assertSee('logo-green_trans-bg-webp.webp')
            ->assertDontSee('TAJEMSTVI')->assertDontSee('/private')->assertHeader('Cache-Control', 'no-store, private');
        $other = User::factory()->create(['role' => 'owner', 'two_factor_secret' => encrypt('other'), 'two_factor_confirmed_at' => now()]);
        $this->actingAs($other)->withSession($this->mfaSession($other))->get('/report/'.$token)->assertNotFound();
        $this->actingAs($this->owner)->withSession($this->mfaSession($this->owner))->post('/audits', ['url' => 'https://example.com/', 'categories' => ['seo']])->assertStatus(503);
        $this->postJson('/admin/crawler/fetch', ['url' => 'https://example.com/'])->assertStatus(503);
    }

    public function test_http_pokracuje_za_cekajicim_browserem_a_jeho_selhani_nepenalizuje_audit(): void
    {
        $this->fixtures();
        config(['browser_audit.enabled' => true, 'browser_audit.queue_enabled' => true]);
        $audit = $this->createAudit();
        $this->complete($audit);
        $this->assertSame('running', $audit->status);
        $this->assertSame('browser', $audit->stage);
        $this->assertSame(3, $audit->pages_processed);
        $this->assertSame(321, DB::table('audit_checks')->count());
        $task = \App\Modules\Browser\BrowserTask::firstOrFail();
        $this->assertSame('queued', $task->status);
        $this->assertSame(0, $task->attempts);
        $this->assertSame(1, $audit->scope['browser_attempts']);
        Queue::assertPushed(\App\Jobs\BrowserTaskJob::class, 1);
        $jobs = DB::table('audit_jobs')->count();
        $this->assertFalse(app(AuditRunner::class)->step($audit->id));
        $this->assertSame($jobs, DB::table('audit_jobs')->count());
        app(\App\Modules\Browser\BrowserTasks::class)->terminal($task->id, 'failed', 'browser_unavailable');
        $this->assertSame('completed', $audit->fresh()->status);
        $this->assertSame(321, DB::table('audit_checks')->count());
        $this->assertSame(60, DB::table('audit_checks')->where('rule_key', 'like', 'browser.%')->where('status', 'unavailable')->count());
    }

    public function test_zruseni_cekajiciho_auditu_pres_admin_zachova_hotove_http_vysledky(): void
    {
        $this->fixtures();
        config(['browser_audit.enabled' => true, 'browser_audit.queue_enabled' => true]);
        $audit = $this->createAudit();
        $this->complete($audit);
        $task = \App\Modules\Browser\BrowserTask::firstOrFail();
        $this->actingAs($this->owner)->withSession($this->mfaSession($this->owner))->post(route('admin.audits.cancel', $audit->id))->assertRedirect();
        $this->assertSame('cancelled', $audit->fresh()->status);
        $this->assertSame('cancelled', $task->fresh()->status);
        $this->assertNull($task->fresh()->input);
        $this->assertSame(3, DB::table('audit_pages')->count());
        $this->assertSame(321, DB::table('audit_checks')->count());
        $this->assertFalse(app(AuditRunner::class)->step($audit->id));
    }

    public function test_kvoty_jsou_sdilene_atomic_a_nepusti_duplicitni_domenu(): void
    {
        config(['audit_pipeline.max_concurrent' => 2, 'audit_pipeline.server_minute' => 1]);
        $first = $this->createAudit('https://alice.github.io/');
        try {
            $this->createAudit('https://sub.alice.github.io/');
            $this->fail('Duplicitní doména nesmí získat kvótu.');
        } catch (CrawlFailure $e) {
            $this->assertSame('duplicate_audit', $e->reason);
        }
        $second = $this->createAudit('https://bob.github.io/');
        $one = app(AuditQuota::class);
        $two = new AuditQuota();
        $this->assertSame(['requests' => 1, 'bytes' => 4096], $one->reserve($first, $first->host, '93.184.216.2', 4096));
        try {
            $two->reserve($second, $second->host, '93.184.216.2', 4096);
            $this->fail('Druhý koordinátor musí respektovat sdílenou IP kvótu.');
        } catch (CrawlFailure $e) {
            $this->assertSame('target_quota', $e->reason);
        }
        try {
            $this->createAudit('https://example.org/');
            $this->fail('Globální souběh nesmí být překročený.');
        } catch (CrawlFailure $e) {
            $this->assertSame('concurrency_limit', $e->reason);
        }
        $this->assertSame(0, (int) Redis::hget($this->prefix.$second->id, 'requests'));
        $one->release($first);
        $one->release($first);
        $third = $this->createAudit('https://example.org/');
        $this->assertSame('queued', $third->status);
    }

    public function test_limity_byty_pozadavky_deadline_a_domenova_hodina(): void
    {
        $audit = $this->createAudit();
        config(['audit_pipeline.max_bytes' => 4096, 'audit_pipeline.domain_hour' => 1]);
        $quota = app(AuditQuota::class);
        $quota->reserve($audit, $audit->host, '93.184.216.2', 4096);
        try {
            $quota->reserve($audit, $audit->host, '93.184.216.2', 4096);
            $this->fail('Datový limit musí blokovat.');
        } catch (CrawlFailure $e) {
            $this->assertSame('audit_budget', $e->reason);
        }
        Redis::hset($this->prefix.$audit->id, 'deadline', 1);
        try {
            $quota->reserve($audit, $audit->host, '93.184.216.2', 4096);
            $this->fail('Deadline musí blokovat.');
        } catch (CrawlFailure $e) {
            $this->assertSame('audit_timeout', $e->reason);
        }
        $quota->release($audit);
        $this->expectException(CrawlFailure::class);
        $this->createAudit();
    }

    public function test_castecny_audit_ukonceni_a_expirace(): void
    {
        config(['audit_pipeline.max_pages' => 1]);
        $this->fixtures();
        $audit = $this->createAudit();
        $this->complete($audit);
        $this->assertSame('partial', $audit->status);
        $this->assertSame('page_limit', $audit->error_code);
        $token = $audit->report_token;
        $audit->update(['expires_at' => now()->subMinute()]);
        $this->artisan('app:maintain-audits')->assertSuccessful();
        $this->assertSame('expired', $audit->fresh()->status);
        $this->assertDatabaseCount('audit_pages', 0);
        $this->assertDatabaseCount('audit_checks', 0);
        $this->assertNull($audit->fresh()->report_token);
        $this->actingAs($this->owner)->withSession($this->mfaSession($this->owner))->get('/report/'.$token)->assertStatus(410);
    }

    public function test_zruseni_behem_pozadavku_neulozi_obsah_a_opakovani_neotevre_audit(): void
    {
        $audit = $this->createAudit();
        $this->fixtures(fn () => app(AuditLifecycle::class)->finish($audit, 'cancelled'));
        $this->complete($audit);
        $this->assertSame('cancelled', $audit->status);
        $this->assertDatabaseCount('audit_pages', 0);
        $this->assertFalse(app(AuditRunner::class)->step($audit->id));
    }

    public function test_vypadek_workeru_ma_omezene_opakovani_a_obnoveni_po_padu(): void
    {
        $mock = $this->createStub(ResourceFetcher::class);
        $mock->method('fetch')->willThrowException(new CrawlFailure('worker_unavailable'));
        $this->app->instance(ResourceFetcher::class, $mock);
        $audit = $this->createAudit();
        $audit->update(['heartbeat_at' => now()->subSeconds(130)]);
        $this->artisan('app:maintain-audits')->assertSuccessful();
        Queue::assertPushed(AuditStep::class, 2);
        $this->complete($audit);
        $this->assertSame('failed', $audit->status);
        $this->assertSame('worker_unavailable', $audit->error_code);
        $this->assertSame(3, DB::table('audit_jobs')->where('status', 'failed')->count());
    }

    public function test_nedostupny_obsah_neni_uspesna_kontrola(): void
    {
        $mock = $this->createStub(ResourceFetcher::class);
        $mock->method('fetch')->willReturnCallback(static function (NormalizedUrl $url, string $kind, string $host, \Closure $permit): FetchResult {
            $permit(['url' => $url->value, 'ip' => '93.184.216.2', 'bytes' => 4096]);
            return new FetchResult($url->value, $url->value, $kind === 'html' ? null : 404, [], errorCode: $kind === 'html' ? 'timeout' : 'unsupported_content_type');
        });
        $this->app->instance(ResourceFetcher::class, $mock);
        $audit = $this->createAudit();
        $this->complete($audit);
        $this->assertSame('partial', $audit->status);
        $this->assertDatabaseCount('audit_checks', 107);
        $this->assertSame(107, DB::table('audit_checks')->where('status', 'unavailable')->whereNull('confidence')->count());
        $this->assertDatabaseCount('audit_findings', 0);
    }

    public function test_discovery_omezuje_hloubku_pocet_a_deduplikuje_fragmenty(): void
    {
        config(['audit_pipeline.max_depth' => 1, 'audit_pipeline.max_discovered' => 3]);
        $audit = $this->createAudit();
        $audit->update(['robots_policy' => ['state' => 'available', 'rules' => [], 'sitemaps' => []]]);
        $discovery = app(\App\Modules\Crawling\Discovery\UrlDiscovery::class);
        $discovery->add($audit, '/kontakt#tym', $audit->normalized_url, 'html_link', 1);
        $discovery->add($audit, '/kontakt', $audit->normalized_url, 'sitemap', 1);
        $discovery->add($audit, '/hluboko', $audit->normalized_url, 'html_link', 2);
        $discovery->add($audit, '/treti', $audit->normalized_url, 'html_link', 1);
        $discovery->add($audit, '/ctvrty', $audit->normalized_url, 'html_link', 1);
        $this->assertDatabaseCount('audit_discovered_urls', 3);
        $this->assertDatabaseHas('audit_discovered_urls', ['reason' => 'depth_limit', 'status' => 'skipped']);
        $this->assertSame(1, DB::table('audit_discovered_urls')->where('url_hash', hash('sha256', 'https://example.com/kontakt'))->count());
    }

    public function test_stary_vlastnik_neuvolni_novou_lease_a_pozadavky_maji_strop(): void
    {
        $first = $this->createAudit();
        $domainKey = $this->prefix.'domain:'.hash_hmac('sha256', $first->registered_domain, config('app.key'));
        Redis::del($domainKey);
        Redis::zadd($this->prefix.'active', time() - 1, $first->id);
        $second = $this->createAudit();
        $quota = new AuditQuota();
        $quota->release($first);
        $this->assertSame($second->id, Redis::get($domainKey));
        config(['audit_pipeline.max_requests' => 1]);
        $quota->reserve($second, $second->host, '93.184.216.2', 4096);
        $this->expectException(CrawlFailure::class);
        $quota->reserve($second, $second->host, '93.184.216.2', 4096);
    }

    public function test_vyber_modulu_a_interni_formular_vyzaduji_mfa(): void
    {
        $this->fixtures();
        $this->get('/admin/audits/create')->assertRedirect('/login');
        $this->actingAs($this->owner)->post('/admin/audits', ['url' => 'https://example.com/', 'categories' => ['seo']])->assertRedirect('/admin/security');
        $this->withSession($this->mfaSession($this->owner))->get('/admin/audits/create')->assertOk()->assertSee('Nový interní audit');
        $this->post('/admin/audits', ['url' => 'https://example.com/', 'categories' => ['seo']])->assertRedirect();
        $audit = Audit::firstOrFail();
        $this->complete($audit);
        $this->assertDatabaseCount('audit_checks', 195);
        $this->assertSame(33, DB::table('audit_checks')->where('category', 'technical')->count());
        $this->get('/report/'.$audit->report_token)->assertOk()->assertDontSee('Zdraví webu a odkazy');
    }

    public function test_rozsirene_vztahy_cache_hreflang_obrazky_a_sitemap(): void
    {
        config(['audit_pipeline.max_pages' => 10]);
        $calls = [];
        $mock = $this->createStub(ResourceFetcher::class);
        $mock->method('fetch')->willReturnCallback(function (NormalizedUrl $url, string $kind, string $host, \Closure $permit) use (&$calls): FetchResult {
            $calls[] = [$url->value, $kind];
            $permit(['url' => $url->value, 'ip' => '93.184.216.2', 'bytes' => 4096]);
            $path = parse_url($url->value, PHP_URL_PATH);
            $html = match ($path) {
                '/robots.txt' => "User-agent: *\nDisallow: /private\n",
                '/sitemap.xml' => '<urlset xmlns:xhtml="http://www.w3.org/1999/xhtml"><url><loc>https://example.com/</loc><xhtml:link rel="alternate" hreflang="de" href="https://outside.example.org/de"/></url><url><loc>https://example.com/orphan</loc></url><url><loc>https://example.com/redirect</loc></url><url><loc>https://example.com/noindex</loc></url></urlset>',
                '/' => file_get_contents(base_path('tests/Fixtures/audit-extended.html')),
                '/redirect' => '<title>Stejny titulek analyzovanych testovacich stranek</title><meta name="description" content="Stejny popis z lokalniho testovaciho webu, ktery slouzi k overeni duplicit ve skutecne analyzovanem vzorku."><link rel="canonical" href="/translated-preferred"><link rel="alternate" hreflang="cs" href="https://example.com/"><a href="/english">Stejna finalni URL</a><h1>English</h1>',
                '/noindex' => '<meta name="robots" content="noindex"><link rel="canonical" href="/preferred"><h1>Vyrazene</h1>',
                default => '<h1>Test</h1>',
            };
            return new FetchResult(
                $url->value,
                $path === '/redirect' ? 'https://example.com/english' : $url->value,
                in_array($path, ['/missing', '/bad.jpg'], true) ? 404 : 200,
                [],
                $path === '/redirect' ? [['url' => $url->value, 'status' => 301, 'location' => 'https://example.com/middle'], ['url' => 'https://example.com/middle', 'status' => 302, 'location' => 'https://example.com/english']] : [],
                html: $html
            );
        });
        $this->app->instance(ResourceFetcher::class, $mock);
        $audit = $this->createAudit();
        $runner = app(AuditRunner::class);
        for ($step = 0; $step < 30 && $runner->step($audit->id); $step++) {
        }
        $this->assertSame('completed', $audit->fresh()->status);
        $home = DB::table('audit_pages')->where('audit_id', $audit->id)->where('url_hash', hash('sha256', 'https://example.com/'))->first();
        $checks = DB::table('audit_checks')->where('audit_page_id', $home->id)->get()->keyBy('rule_key');
        $this->assertSame('info', $checks['links.redirected']->status);
        foreach (['links.target_status', 'links.chains', 'links.noindex', 'links.noncanonical', 'images.broken', 'metadata.title_duplicates', 'metadata.description_duplicates', 'hreflang.canonical'] as $id) {
            $this->assertSame('warning', $checks[$id]->status, $id);
        }
        $this->assertSame(1, json_decode($checks['images.broken']->evidence, true)['count']);
        $this->assertSame(2, json_decode($checks['hreflang.targets']->evidence, true)['unverified_targets']);
        $orphan = DB::table('audit_pages')->where('url_hash', hash('sha256', 'https://example.com/orphan'))->first();
        $this->assertDatabaseHas('audit_checks', ['audit_page_id' => $orphan->id, 'rule_key' => 'links.potential_orphan', 'status' => 'warning', 'confidence' => 0.65]);
        $this->assertDatabaseHas('audit_checks', ['audit_page_id' => $orphan->id, 'rule_key' => 'links.depth', 'status' => 'unavailable', 'confidence' => null]);
        $noindex = DB::table('audit_pages')->where('url_hash', hash('sha256', 'https://example.com/noindex'))->first();
        $this->assertDatabaseHas('audit_checks', ['audit_page_id' => $noindex->id, 'rule_key' => 'sitemap.noindex', 'status' => 'warning']);
        $this->assertCount(0, array_filter($calls, fn ($call) => $call[0] === 'https://example.com/english'));
        $redirectHash = DB::table('audit_pages')->where('audit_id', $audit->id)->where('url_hash', hash('sha256', 'https://example.com/redirect'))->value('content_hash');
        $cachedHash = DB::table('audit_pages')->where('audit_id', $audit->id)->where('url_hash', hash('sha256', 'https://example.com/english'))->value('content_hash');
        $this->assertNotSame(hash('sha256', ''), $cachedHash);
        $this->assertSame($redirectHash, $cachedHash);
        $this->assertCount(2, array_filter($calls, fn ($call) => $call[1] === 'image'));
        $this->assertStringNotContainsString('Stejny titulek', DB::table('audit_pages')->where('id', $home->id)->value('analysis'));
        $this->actingAs($this->owner)->withSession($this->mfaSession($this->owner))->get('/report/'.$audit->fresh()->report_token)
            ->assertOk()->assertSee('Detekované technologie')->assertSee('WooCommerce')->assertSee('Hreflang a vícejazyčnost')->assertSee('Obrázky')->assertDontSee('Opakovany popis');
    }

    public function test_vysledky_neprijmou_stranku_jineho_auditu(): void
    {
        $this->fixtures();
        $first = $this->createAudit();
        $this->complete($first);
        $second = $this->createAudit('https://example.org/');
        $page = DB::table('audit_pages')->where('audit_id', $first->id)->first();
        $result = (new \App\Modules\Checks\Shared\RuleCatalog())->all()[0]->evaluate(new \App\Modules\Audit\Data\PageSnapshot('https://example.org/', 200, [], ''));
        $this->expectException(CrawlFailure::class);
        app(\App\Modules\Audit\AuditResultStore::class)->check($second, $page->id, $result);
    }

    public function test_expirace_behem_pozadavku_neobnovi_discovery_ani_vysledky(): void
    {
        $audit = $this->createAudit();
        $this->fixtures(function () use ($audit): void {
            $audit->update(['expires_at' => now()->subSecond()]);
            $this->artisan('app:maintain-audits')->assertSuccessful();
        });
        $this->complete($audit);
        $this->assertSame('expired', $audit->status);
        foreach (['audit_pages', 'audit_checks', 'audit_discovered_urls', 'audit_events', 'audit_jobs'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
    }

    public function test_krok_zamceny_jinym_workerem_neprovede_pozadavek(): void
    {
        $audit = $this->createAudit();
        $mock = $this->createMock(ResourceFetcher::class);
        $mock->expects($this->never())->method('fetch');
        $this->app->instance(ResourceFetcher::class, $mock);
        $lock = \Illuminate\Support\Facades\Cache::store('redis')->lock('audit-step:'.$audit->id, 100);
        $this->assertTrue($lock->get());
        try {
            $this->assertFalse(app(AuditRunner::class)->step($audit->id));
            $this->assertDatabaseCount('audit_jobs', 0);
        } finally {
            $lock->release();
        }
    }

    public function test_ipv6_kvota_pouziva_kanonickou_ip_a_neprijme_zaporne_byty(): void
    {
        $audit = $this->createAudit();
        config(['audit_pipeline.server_minute' => 1]);
        app(AuditQuota::class)->reserve($audit, $audit->host, '2606:4700::1111', 4096);
        try {
            app(AuditQuota::class)->reserve($audit, $audit->host, '2606:4700:0:0:0:0:0:1111', 4096);
            $this->fail('Jiné znění stejné IP nesmí obejít kvótu.');
        } catch (CrawlFailure $e) {
            $this->assertSame('target_quota', $e->reason);
        }
        $this->expectException(CrawlFailure::class);
        app(AuditQuota::class)->reserve($audit, $audit->host, '93.184.216.2', -4096);
    }

    public function test_cache_a_vztahy_nepretecou_mezi_audity(): void
    {
        $this->fixtures();
        $first = $this->createAudit();
        $this->complete($first);
        $second = $this->createAudit('https://example.org/');
        $this->complete($second);
        $checks = DB::table('audit_checks')->where('audit_id', $second->id)->where('rule_key', 'metadata.title_duplicates')->get();
        foreach ($checks as $check) {
            $this->assertSame(0, json_decode($check->evidence, true)['count']);
        }
        $this->assertSame(5, $second->fresh()->requests_reserved);
        $this->actingAs($this->owner)->withSession($this->mfaSession($this->owner))->post('/admin/audits/'.$first->id.'/cancel')->assertRedirect();
        $other = User::factory()->create(['role' => 'owner', 'two_factor_secret' => encrypt('other'), 'two_factor_confirmed_at' => now()]);
        $this->actingAs($other)->withSession($this->mfaSession($other))->post('/admin/audits/'.$first->id.'/cancel')->assertNotFound();
    }

    public function test_report_escapuje_dukazy_popisy_a_nevytvari_cizi_aktivni_odkazy(): void
    {
        $this->fixtures();
        $audit = $this->createAudit();
        $this->complete($audit);
        $payload = '<script src="https://outside.example.org/steal"></script>';
        DB::table('audit_checks')->where('audit_id', $audit->id)->where('rule_key', 'seo.title')->update(['explanation' => $payload, 'recommendation' => '<img src=x onerror=alert(1)>', 'evidence' => json_encode(['reason' => $payload])]);
        $response = $this->actingAs($this->owner)->withSession($this->mfaSession($this->owner))->get('/report/'.$audit->report_token);
        $response->assertOk()->assertSee('<script src="[URL odstraněna]"></script>')->assertDontSee($payload, false)->assertDontSee('<img src=x onerror=', false);
        $response->assertDontSee('https://outside.example.org/steal', false);
        $response->assertDontSee('href="https://outside.example.org/', false)->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_head_405_a_timeout_nejsou_broken_images_a_limit_je_sdileny(): void
    {
        $mock = $this->createStub(ResourceFetcher::class);
        $mock->method('fetch')->willReturnCallback(static function (NormalizedUrl $url, string $kind, string $host, \Closure $permit): FetchResult {
            $permit(['url' => $url->value, 'ip' => '93.184.216.2', 'bytes' => 4096]);
            $path = parse_url($url->value, PHP_URL_PATH);
            return new FetchResult($url->value, $url->value, $kind === 'image' ? ($path === '/a.png' ? 405 : null) : 200, [], html: match ($kind) {
                'robots' => "User-agent: *\nDisallow:\n", 'sitemap' => '<urlset/>',
                'html' => '<h1>Test</h1><img src="/a.png"><img src="/b.png">', default => '',
            }, errorCode: $path === '/b.png' ? 'timeout' : null);
        });
        $this->app->instance(ResourceFetcher::class, $mock);
        $audit = $this->createAudit();
        $this->complete($audit);
        $check = DB::table('audit_checks')->where('audit_id', $audit->id)->where('rule_key', 'images.broken')->first();
        $this->assertSame('unavailable', $check->status);
        $this->assertNull($check->confidence);
        $this->assertSame(['count' => 0, 'known_targets' => 0, 'unverified_targets' => 2], json_decode($check->evidence, true));
        $this->assertSame(5, $audit->fresh()->requests_reserved);
    }

    public function test_sitemap_prislusnost_a_nizsi_hloubka_neztrati_robots_omezeni(): void
    {
        config(['audit_pipeline.max_depth' => 1]);
        $audit = $this->createAudit();
        $audit->update(['robots_policy' => ['state' => 'available', 'rules' => [['path' => '/private', 'allow' => false]], 'sitemaps' => []]]);
        $discovery = app(\App\Modules\Crawling\Discovery\UrlDiscovery::class);
        $discovery->add($audit, '/deep', $audit->normalized_url, 'html_link', 2);
        $discovery->add($audit, '/deep', $audit->normalized_url, 'sitemap', 1);
        $this->assertDatabaseHas('audit_discovered_urls', ['url_hash' => hash('sha256', 'https://example.com/deep'), 'status' => 'pending', 'in_sitemap' => true, 'depth' => 1]);
        $discovery->add($audit, '/private', $audit->normalized_url, 'html_link', 2);
        $discovery->add($audit, '/private', $audit->normalized_url, 'sitemap', 0);
        $this->assertDatabaseHas('audit_discovered_urls', ['url_hash' => hash('sha256', 'https://example.com/private'), 'status' => 'skipped', 'reason' => 'robots_disallow', 'in_sitemap' => true]);
    }
}
