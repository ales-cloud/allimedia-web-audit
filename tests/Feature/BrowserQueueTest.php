<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\BrowserTaskJob;
use App\Models\User;
use App\Modules\Audit\Audit;
use App\Modules\Audit\AuditLifecycle;
use App\Modules\Audit\FixtureAudit;
use App\Modules\Browser\BrowserObservation;
use App\Modules\Browser\BrowserResultStore;
use App\Modules\Browser\BrowserTask;
use App\Modules\Browser\BrowserTaskPresentation;
use App\Modules\Browser\BrowserTaskProcessor;
use App\Modules\Browser\BrowserTasks;
use App\Modules\Crawling\CrawlFailure;
use App\Modules\Integrations\Lighthouse\DisabledLighthouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class BrowserQueueTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<BrowserTask> */
    private array $claimed = [];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Storage::fake('local');
        config(['database.redis.cache.database' => 15, 'cache.prefix' => 'test-browser-queue:'.Str::uuid().':', 'browser_audit.enabled' => true, 'browser_audit.queue_enabled' => true,
            'browser_audit.socket' => '/tmp/neexistujici-browser.sock', 'public_reports.fixtures_enabled' => true]);
    }

    protected function tearDown(): void
    {
        foreach ($this->claimed as $task) {
            app(BrowserTasks::class)->release($task);
        }
        parent::tearDown();
    }

    private function audit(): Audit
    {
        $audit = app(FixtureAudit::class)->create(['technical', 'seo'], hash('sha256', (string) Str::uuid()));
        app(FixtureAudit::class)->step($audit->id);
        $audit->refresh()->update(['public_preview_enabled' => false, 'started_at' => now()]);
        return $audit->fresh();
    }

    private function enqueue(?Audit $audit = null, int $priority = 0): BrowserTask
    {
        $audit ??= $this->audit();
        $page = DB::table('audit_pages')->where('audit_id', $audit->id)->value('id');
        return app(BrowserTasks::class)->enqueue($audit, $page, 'https://fixture.example.com/', '<h1>Soukromý podklad</h1>', $priority);
    }

    private function claim(BrowserTask $task): BrowserTask
    {
        $claimed = app(BrowserTasks::class)->claim($task->id);
        $this->assertNotNull($claimed);
        $this->claimed[] = $claimed;
        return $claimed;
    }

    private function observation(): BrowserObservation
    {
        config(['browser_audit.viewports.desktop' => [1, 1]]);
        $measure = array_fill_keys(['overflow_px', 'offscreen', 'small_text', 'small_targets', 'oversized_images', 'overflowing_forms', 'sampled_elements', 'document_height'], 0);
        return BrowserObservation::fromWire(['schema' => 1, 'source' => 'chromium_snapshot', 'engine' => '156.0.8078.4', 'measured_at' => '2026-10-12T10:00:00.000Z',
            'sandbox' => ['verified' => true, 'namespace' => true, 'seccomp' => true], 'resources' => ['cpu_usec' => 1200, 'memory_peak_sampled_bytes' => 2000, 'pids_peak_sampled' => 3, 'duration_ms' => 50, 'cookie' => 'SECRET'],
            'viewports' => [['key' => 'desktop', 'width' => 1, 'height' => 1, 'measurement' => $measure,
                'network' => ['requested' => 1, 'successful' => 1, 'blocked' => 0, 'script_errors' => 0, 'javascript_state' => 'no_external_scripts_observed'],
                'accessibility' => ['version' => '4.11.0', 'violations' => [], 'incomplete' => [], 'passes' => [], 'inapplicable' => []],
                'screenshot' => 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
                'full_screenshot' => 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=']]]);
    }

    public function test_jedna_uloha_sifrovany_vstup_a_oddeleny_prioritni_job_bez_html(): void
    {
        $task = $this->enqueue(priority: 1);
        $audit = Audit::findOrFail($task->audit_id);
        $again = $this->enqueue($audit);
        $this->assertSame($task->id, $again->id);
        $this->assertSame(1, BrowserTask::count());
        $this->assertSame(1, $audit->fresh()->scope['browser_attempts']);
        $this->assertStringNotContainsString('Soukromý podklad', DB::table('browser_tasks')->value('input'));
        $job = new BrowserTaskJob($task->id, 1);
        $this->assertSame('browser-priority', $job->queue);
        $this->assertStringNotContainsString('Soukromý podklad', serialize($job));
        $this->assertStringNotContainsString('fence', $task->toJson());
    }

    public function test_limit_cekajicich_vypnuti_a_verejny_nahled_neprijmou_ulohu(): void
    {
        $this->enqueue();
        config(['browser_audit.max_pending' => 1]);
        $audit = $this->audit();
        $page = DB::table('audit_pages')->where('audit_id', $audit->id)->value('id');
        $tasks = app(BrowserTasks::class);
        $this->assertNull($tasks->enqueue($audit, $page, 'https://fixture.example.com/', '<h1>Test</h1>'));
        config(['browser_audit.max_pending' => 10, 'browser_audit.queue_enabled' => false]);
        $this->assertNull($tasks->enqueue($audit, $page, 'https://fixture.example.com/', '<h1>Test</h1>'));
        config(['browser_audit.queue_enabled' => true]);
        $audit->update(['public_preview_enabled' => true]);
        $this->assertNull($tasks->enqueue($audit, $page, 'https://fixture.example.com/', '<h1>Test</h1>'));
        $this->assertArrayNotHasKey('browser_attempts', $audit->fresh()->scope);
    }

    public function test_cizi_stranka_a_nadmerny_podklad_neutrati_pokus(): void
    {
        $a = $this->audit();
        $b = $this->audit();
        $page = DB::table('audit_pages')->where('audit_id', $b->id)->value('id');
        $tasks = app(BrowserTasks::class);
        $this->assertNull($tasks->enqueue($a, $page, 'https://fixture.example.com/', '<h1>Test</h1>'));
        $this->assertNull($tasks->enqueue($b, $page, 'https://fixture.example.com/', str_repeat('x', 524289)));
        $this->assertArrayNotHasKey('browser_attempts', $a->fresh()->scope);
    }

    public function test_skutecny_redis_slot_nepusti_dva_audity_a_cizi_fence_neuvolni_zamek(): void
    {
        $a = $this->claim($this->enqueue());
        $b = $this->enqueue();
        $tasks = app(BrowserTasks::class);
        $this->assertNull($tasks->claim($b->id));
        $this->assertFalse(Cache::store('redis')->lock('browser-render-slot', 60, (string) Str::uuid())->release());
        $this->assertNull($tasks->claim($b->id));
        $tasks->release($a);
        $this->claim($b);
    }

    public static function phases(): array
    {
        return array_combine(BrowserTask::ACTIVE, array_map(fn ($phase) => [$phase], BrowserTask::ACTIVE));
    }

    #[DataProvider('phases')]
    public function test_zruseni_v_kazde_fazi_odmitne_opozdeny_vysledek(string $phase): void
    {
        $task = $this->enqueue();
        if ($phase !== 'queued') {
            $task = $this->claim($task);
            app(BrowserTasks::class)->guard($task->id, $task->fence, $phase);
        }
        app(BrowserTasks::class)->terminal($task->id, 'cancelled', 'audit_cancelled');
        $this->assertSame('cancelled', $task->fresh()->status);
        $this->assertNull($task->fresh()->input);
        try {
            app(BrowserTasks::class)->guard($task->id, $task->fence ?? (string) Str::uuid());
            $this->fail('Opožděný worker nesmí pokračovat.');
        } catch (CrawlFailure $exception) {
            $this->assertSame('browser_task_stale', $exception->reason);
        }
        $this->assertSame(0, DB::table('browser_sessions')->count());
    }

    public function test_nepotvrzeny_stop_neuvolni_slot_a_cizi_fence_nemeni_stav(): void
    {
        $task = $this->claim($this->enqueue());
        $tasks = app(BrowserTasks::class);
        $tasks->terminal($task->id, 'failed', 'browser_failed', (string) Str::uuid());
        $this->assertSame('preparing', $task->fresh()->status);
        $tasks->terminal($task->id, 'cancelled', 'audit_cancelled', $task->fence);
        $this->assertTrue(Cache::store('redis')->lock('browser-render-slot', 60, $task->fence)->isOwnedByCurrentProcess());
    }

    public function test_opozdene_selhani_duplicitniho_doruceni_nezrusi_bezici_ulohu(): void
    {
        $task = $this->claim($this->enqueue());
        (new BrowserTaskJob($task->id))->failed(new \RuntimeException());
        $this->assertSame('preparing', $task->fresh()->status);
    }

    public function test_recovery_lease_a_outboxu_neopakuje_render(): void
    {
        $task = $this->claim($this->enqueue());
        $task->update(['lease_until' => now()->subSecond()]);
        $prefix = app(BrowserTasks::class)->artifactPrefix($task);
        Storage::disk('local')->put('audits/'.$task->audit_id.'/'.$prefix.'unfinished.png', 'partial');
        app(BrowserTasks::class)->recover();
        $this->assertSame('failed', $task->fresh()->status);
        $this->assertSame('browser_lease_expired', $task->fresh()->error_code);
        $this->assertSame(1, $task->fresh()->attempts);
        $this->assertSame([], Storage::disk('local')->files('audits/'.$task->audit_id));
        $this->assertNull(app(BrowserTasks::class)->claim($task->id));
        $pending = $this->enqueue();
        $pending->update(['dispatched_at' => null]);
        app(BrowserTasks::class)->recover();
        $this->assertSame(2, $pending->fresh()->dispatches);
        Queue::assertPushed(BrowserTaskJob::class);
    }

    public function test_deadline_a_expirace_nezustanou_running(): void
    {
        $task = $this->enqueue();
        $task->update(['deadline_at' => now()->subSecond()]);
        app(BrowserTasks::class)->recover();
        $this->assertSame('failed', $task->fresh()->status);
        $other = $this->enqueue();
        Audit::findOrFail($other->audit_id)->update(['expires_at' => now()->subSecond()]);
        app(BrowserTasks::class)->recover();
        $this->assertSame('expired', $other->fresh()->status);
    }

    public function test_zruseni_auditu_zastavi_browser_a_selhanim_browseru_se_nepokazi_http(): void
    {
        $task = $this->enqueue();
        $audit = Audit::findOrFail($task->audit_id);
        app(AuditLifecycle::class)->finish($audit, 'cancelled');
        $this->assertSame('cancelled', $task->fresh()->status);
        $other = $this->enqueue();
        $audit = Audit::findOrFail($other->audit_id);
        $this->assertTrue(app(BrowserTasks::class)->await($audit, 'completed', null));
        app(BrowserTasks::class)->terminal($other->id, 'failed', 'browser_failed');
        $this->assertSame('completed', $audit->fresh()->status);
    }

    public function test_atomicke_ulozeni_fence_pravidel_a_snimku_zachova_dokoncene_vysledky(): void
    {
        $task = $this->claim($this->enqueue());
        app(BrowserTaskProcessor::class)->complete($task, $this->observation());
        $this->assertSame('completed', $task->fresh()->status);
        $this->assertSame(20, DB::table('audit_checks')->where('audit_page_id', $task->audit_page_id)->where('rule_key', 'like', 'browser.%')->count());
        $this->assertSame(1, DB::table('browser_sessions')->count());
        $this->assertSame(2, DB::table('audit_assets')->count());
        app(BrowserTasks::class)->terminal($task->id, 'cancelled', 'audit_cancelled');
        $this->assertSame('completed', $task->fresh()->status);
        $this->assertCount(2, Storage::disk('local')->files('audits/'.$task->audit_id));
        $this->assertArrayNotHasKey('cookie', $task->fresh()->resources);
        $owner = User::factory()->create(['role' => 'owner', 'two_factor_secret' => encrypt('TEST'), 'two_factor_confirmed_at' => now()]);
        $audit = Audit::findOrFail($task->audit_id);
        $audit->update(['user_id' => $owner->id]);
        foreach (DB::table('audit_assets')->get() as $asset) {
            $this->actingAs($owner)->withSession($this->mfaSession($owner))->get(route('admin.browser.asset', [$audit->id, $asset->id]))->assertOk()->assertHeader('Content-Type', 'image/png');
        }
        $audit->update(['expires_at' => now()->subSecond()]);
        app(\App\Modules\Reports\ReportRetention::class)->expire($audit);
        $this->assertSame([], Storage::disk('local')->files('audits/'.$task->audit_id));
    }

    public function test_zruseni_behem_stagingu_uklidi_soubory_a_neulozi_session(): void
    {
        $task = $this->claim($this->enqueue());
        $audit = Audit::findOrFail($task->audit_id);
        $guards = 0;
        try {
            app(BrowserResultStore::class)->save($audit, $task->audit_page_id, $this->observation(), function () use ($task, &$guards): void {
                if (++$guards === 3) {
                    app(BrowserTasks::class)->terminal($task->id, 'cancelled', 'audit_cancelled');
                }
                app(BrowserTasks::class)->guard($task->id, $task->fence);
            }, prefix: app(BrowserTasks::class)->artifactPrefix($task));
            $this->fail('Zrušení musí zamítnout commit.');
        } catch (CrawlFailure) {
            $this->assertSame(0, DB::table('browser_sessions')->count());
            $this->assertSame([], Storage::disk('local')->files('audits/'.$task->audit_id));
        }
    }

    public function test_monitoring_prijme_retezec_heartbeat_z_redis_a_odmitne_stary_nebo_budouci(): void
    {
        config(['browser_audit.enabled' => false]);
        $owner = User::factory()->create(['role' => 'owner', 'two_factor_secret' => encrypt('TEST'), 'two_factor_confirmed_at' => now()]);
        $store = Cache::store('redis');
        try {
            $store->put('browser:queue-heartbeat', (string) time(), 90);
            $this->actingAs($owner)->withSession($this->mfaSession($owner))->get(route('admin.browser.index'))
                ->assertOk()->assertSee('Worker odpovídá');
            foreach ([-180, 3600] as $offset) {
                $store->put('browser:queue-heartbeat', (string) (time() + $offset), 90);
                $this->get(route('admin.browser.index'))->assertOk()->assertSee('Worker nepotvrdil dostupnost');
            }
        } finally {
            $store->forget('browser:queue-heartbeat');
        }
    }

    public function test_monitoring_mfa_vlastnictvi_redakce_a_zruseni(): void
    {
        $task = $this->enqueue();
        $owner = User::factory()->create(['role' => 'owner', 'two_factor_secret' => encrypt('TEST'), 'two_factor_confirmed_at' => now()]);
        $audit = Audit::findOrFail($task->audit_id);
        $audit->update(['user_id' => $owner->id]);
        $this->get(route('admin.browser.index'))->assertRedirect(route('login'));
        $this->actingAs($owner)->get(route('admin.browser.index'))->assertRedirect(route('admin.security'));
        $this->withSession($this->mfaSession($owner))->get(route('admin.browser.index'))->assertOk()->assertSee('Čeká ve frontě')->assertDontSee('Soukromý podklad');
        $this->post(route('admin.browser.cancel', $task->id))->assertRedirect(route('admin.browser.index'));
        $this->assertSame('cancelled', $task->fresh()->status);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'browser.cancel']);
        $other = User::factory()->create(['role' => 'owner', 'two_factor_secret' => encrypt('OTHER'), 'two_factor_confirmed_at' => now()]);
        $this->actingAs($other)->withSession($this->mfaSession($other))->post(route('admin.browser.cancel', $task->id))->assertNotFound();
        $row = (new BrowserTaskPresentation())->task($task);
        $this->assertArrayNotHasKey('input', $row);
        $this->assertArrayNotHasKey('fence', $row);
    }

    public function test_selhani_commit_u_snimku_vrati_transakci_a_smaze_staging(): void
    {
        $task = $this->claim($this->enqueue());
        try {
            app(BrowserResultStore::class)->save(
                Audit::findOrFail($task->audit_id),
                $task->audit_page_id,
                $this->observation(),
                fn () => app(BrowserTasks::class)->guard($task->id, $task->fence),
                static fn () => throw new CrawlFailure('browser_storage_failed'),
                app(BrowserTasks::class)->artifactPrefix($task)
            );
            $this->fail('Selhání ukládání musí vrátit transakci.');
        } catch (CrawlFailure $exception) {
            $this->assertSame('browser_storage_failed', $exception->reason);
            $this->assertSame(0, DB::table('browser_sessions')->count());
            $this->assertSame(0, DB::table('audit_assets')->count());
            $this->assertSame([], Storage::disk('local')->files('audits/'.$task->audit_id));
        }
    }

    public function test_lighthouse_neaktivuje_ani_zmena_konfigurace(): void
    {
        $this->assertFalse(config('browser_audit.lighthouse_enabled'));
        config(['browser_audit.lighthouse_enabled' => true]);
        $this->expectException(CrawlFailure::class);
        (new DisabledLighthouse())->measure('https://fixture.example.com/');
    }
}
