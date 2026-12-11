<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\PdfReportJob;
use App\Models\User;
use App\Modules\Audit\Audit;
use App\Modules\Audit\FixtureAudit;
use App\Modules\Browser\BrowserTask;
use App\Modules\Browser\BrowserTasks;
use App\Modules\Reports\AI\TechnicalBundle;
use App\Modules\Reports\Pdf\PdfReport;
use App\Modules\Reports\Pdf\PdfTasks;
use App\Modules\Reports\ReportRetention;
use App\Modules\Reports\ReportReviews;
use App\Modules\Reports\ReportSnapshot;
use App\Modules\Reports\Scoring\ScoreSnapshots;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class PrivateArtifactRecoveryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Storage::fake('local');
        config(['public_reports.fixtures_enabled' => true, 'pdf_reports.enabled' => true]);
    }

    private function audit(): Audit
    {
        return app(FixtureAudit::class)->create(['seo'], hash('sha256', (string) Str::uuid()));
    }

    public function test_uklid_projde_pres_sto_koncovych_uloh_a_opakuje_neuspesne_smazani(): void
    {
        $browserTasks = app(BrowserTasks::class);
        $pdfTasks = app(PdfTasks::class);
        $disk = Storage::disk('local');
        $blocked = [];
        for ($i = 1; $i <= 105; $i++) {
            $audit = $this->audit();
            $id = sprintf('00000000-0000-4000-8000-%012d', $i);
            $attributes = ['audit_id' => $audit->id, 'status' => 'failed', 'fence' => (string) Str::uuid(), 'deadline_at' => now()->subMinute()];
            $browser = (new BrowserTask())->forceFill(['id' => $id] + $attributes);
            $browser->save();
            $pdf = (new PdfReport())->forceFill(['id' => $id, 'selection_hash' => hash('sha256', $id), 'packages' => ['seo']] + $attributes);
            $pdf->save();
            foreach (['audits/'.$audit->id.'/'.$browserTasks->artifactPrefix($browser).Str::uuid().'.png', $pdfTasks->key($pdf)] as $key) {
                if ($i === 1) {
                    $disk->makeDirectory($key);
                    $blocked[] = $key;
                } else {
                    $disk->put($key, 'Syntetický nedokončený soubor');
                }
            }
        }

        for ($i = 0; $i < 2; $i++) {
            $browserTasks->recover();
            $pdfTasks->recover();
            $this->assertSame(104, BrowserTask::whereNotNull('artifacts_cleaned_at')->count());
            $this->assertSame(104, PdfReport::whereNotNull('artifacts_cleaned_at')->count());
            $this->assertSame([], $disk->allFiles('audits'));
        }

        foreach ($blocked as $key) {
            $disk->deleteDirectory($key);
            $disk->put($key, 'Obnovený syntetický soubor');
        }
        $browserTasks->recover();
        $pdfTasks->recover();
        $this->assertSame(105, BrowserTask::whereNotNull('artifacts_cleaned_at')->count());
        $this->assertSame(105, PdfReport::whereNotNull('artifacts_cleaned_at')->count());
        $this->assertSame([], $disk->allFiles('audits'));
    }

    public function test_expirace_snimku_zachova_evidenci_pri_vypadku_a_odstrani_ji_po_obnove(): void
    {
        $audit = $this->audit();
        app(FixtureAudit::class)->step($audit->id);
        $session = (string) Str::uuid();
        DB::table('browser_sessions')->insert([
            'id' => $session, 'audit_id' => $audit->id, 'status' => 'completed',
            'audit_page_id' => DB::table('audit_pages')->where('audit_id', $audit->id)->value('id'), 'expires_at' => $audit->expires_at,
        ]);
        $asset = (string) Str::uuid();
        $key = 'audits/'.$audit->id.'/'.$asset.'.png';
        DB::table('audit_assets')->insert([
            'id' => $asset, 'audit_id' => $audit->id, 'browser_session_id' => $session, 'private_key' => $key,
            'type' => 'screenshot', 'size' => 3, 'mime' => 'image/png', 'expires_at' => $audit->expires_at,
        ]);
        $disk = Storage::disk('local');
        $disk->put($key, 'PNG');
        $root = rtrim($disk->path(''), '/');
        $offline = $root.'-'.Str::uuid();
        $this->assertTrue(rename($root, $offline));
        try {
            $audit->update(['expires_at' => now()->subDays(31)]);
            $retention = app(ReportRetention::class);
            $retention->expire($audit);
            $retention->prune();
            $this->assertDatabaseHas('audits', ['id' => $audit->id, 'status' => 'expired', 'report_token' => null]);
            $this->assertDatabaseHas('audit_assets', ['id' => $asset, 'browser_session_id' => null]);
            $this->assertDatabaseMissing('browser_sessions', ['id' => $session]);
            $this->assertFileExists($offline.'/'.$key);
        } finally {
            $this->assertTrue(rename($offline, $root));
        }
        $retention->prune();
        $retention->prune();
        $disk->assertMissing($key);
        $this->assertDatabaseMissing('audit_assets', ['id' => $asset]);
        $this->assertDatabaseMissing('audits', ['id' => $audit->id]);
    }

    public function test_zip_po_sigkill_se_uklidi_a_bezici_export_zustane_zamceny(): void
    {
        $disk = Storage::disk('local');
        $stage = $disk->path('report-exports/'.Str::uuid());
        $disk->makeDirectory('report-exports/'.basename($stage));
        $process = new Process([PHP_BINARY, '-r', <<<'CODE'
            $directory = $argv[1];
            $handle = fopen($directory, 'rb');
            if ($handle === false || !flock($handle, LOCK_EX)) {
                exit(1);
            }
            file_put_contents($directory.'/bundle.zip.Abc123', 'Syntetický rozpracovaný ZIP');
            touch($directory, time() - 7200);
            echo "READY\n";
            sleep(25);
            CODE, $stage], timeout: 30);
        $process->start();
        try {
            $this->assertTrue($process->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'READY')));
            $auditDir = 'audits/'.Str::uuid();
            $legacy = $auditDir.'/export-'.Str::uuid().'.zip.Abc123';
            $unrelated = $auditDir.'/export-zachovat.zip';
            $disk->put($legacy, 'Starší syntetický export');
            $disk->put($unrelated, 'Syntetický soubor mimo úklid');
            touch($disk->path($legacy), time() - 7200);
            $bundle = app(TechnicalBundle::class);
            $bundle->prune();
            $disk->assertMissing($legacy);
            $disk->assertExists($unrelated);
            $this->assertFileExists($stage.'/bundle.zip.Abc123');

            $process->signal(SIGKILL);
            $process->wait();
            $this->assertSame(SIGKILL, $process->getTermSignal());
            $bundle->prune();
            $bundle->prune();
            $this->assertDirectoryDoesNotExist($stage);
            $disk->assertExists($unrelated);
        } finally {
            $process->stop(0);
        }
    }

    public function test_ztracena_pdf_zprava_ma_omezene_znovudoruceni_a_stary_worker_nema_narok(): void
    {
        $audit = $this->audit();
        $audit->update(['status' => 'completed']);
        $tasks = app(PdfTasks::class);
        $queued = $tasks->enqueue($audit, ['seo']);
        Queue::assertPushed(PdfReportJob::class, 1);
        $tasks->recover();
        Queue::assertPushed(PdfReportJob::class, 1);
        $this->travel(61)->seconds();
        app(PdfTasks::class)->recover();
        Queue::assertPushed(PdfReportJob::class, 2);
        $this->assertSame($queued->queue_token, $queued->fresh()->queue_token);

        $this->travel(180)->seconds();
        $tasks->recover();
        $recovered = $queued->fresh();
        $this->assertNotSame($queued->queue_token, $recovered->queue_token);
        $this->assertGreaterThan($queued->deadline_at, $recovered->deadline_at);
        $this->assertNull($tasks->claim($queued->id, $queued->queue_token));
        $this->assertNull($tasks->claim($queued->id));
        $this->travel(180)->seconds();
        $tasks->recover();
        $this->assertSame('failed', $queued->fresh()->status);
        Queue::assertPushed(PdfReportJob::class, 3);

        $retry = $tasks->enqueue($audit, ['seo']);
        $this->assertSame($queued->id, $retry->id);
        $this->assertNotSame($recovered->queue_token, $retry->queue_token);
        $this->assertNull($retry->error_code);
        $this->assertNull($tasks->claim($retry->id, $recovered->queue_token));
        $firstWorker = $tasks->claim($retry->id, $retry->queue_token);
        $this->assertNotNull($firstWorker);
        $this->assertNull($tasks->claim($retry->id, $retry->queue_token));

        $key = $tasks->key($firstWorker);
        Storage::disk('local')->put($key, 'PDF ponechané přerušeným workerem');
        $this->travel(61)->seconds();
        app(PdfTasks::class)->recover();
        $this->assertSame('failed', $firstWorker->fresh()->status);
        Storage::disk('local')->assertMissing($key);
        $retry = $tasks->enqueue($audit, ['seo']);
        $secondWorker = $tasks->claim($retry->id, $retry->queue_token);
        $this->assertNotNull($secondWorker);
        $this->assertNotSame($firstWorker->fence, $secondWorker->fence);
        $tasks->fail($firstWorker->id, 'test_stareho_workera', $firstWorker->fence);
        $this->assertSame('running', $secondWorker->fresh()->status);
    }

    public function test_obnova_pdf_odmitne_odvolane_schvaleni_zmeneny_snapshot_a_expiraci(): void
    {
        $audit = $this->audit();
        $audit->update(['status' => 'completed']);
        $audit->update(['user_id' => User::factory()->create()->id]);
        app(ScoreSnapshots::class)->forAudit($audit);
        $reviews = app(ReportReviews::class);
        $input = ['snapshot_hash' => app(ReportSnapshot::class)->hash($audit), 'summary' => 'Syntetické shrnutí potvrzuje rozsah tohoto testu.'];
        $reviews->save($audit, $input + ['action' => 'approve']);
        $tasks = app(PdfTasks::class);
        $approved = $tasks->enqueue($audit, ['seo']);
        $reviews->save($audit, $input + ['action' => 'save']);
        $tasks->recover();
        $this->assertSame('pdf_task_stale', $approved->fresh()->error_code);
        $this->assertNull($tasks->claim($approved->id, $approved->queue_token));

        $draft = $tasks->enqueue($audit, ['seo']);
        $this->assertNotSame($approved->id, $draft->id);
        $audit->update(['rules_version' => 'synteticka-zmena']);
        $this->assertNull($tasks->claim($draft->id, $draft->queue_token));
        $this->assertSame('pdf_task_stale', $draft->fresh()->error_code);

        $expired = $tasks->enqueue($audit, ['seo']);
        $audit->update(['expires_at' => now()->subSecond()]);
        app(ReportRetention::class)->expire($audit);
        $tasks->recover();
        $this->assertNull($tasks->claim($expired->id, $expired->queue_token));
        $this->assertSame('failed', $expired->fresh()->status);
        Queue::assertPushed(PdfReportJob::class, 3);
    }
}
