<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Audit\FixtureAudit;
use App\Modules\Browser\BrowserTasks;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class BrowserStorageConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    public static function terminalStates(): array
    {
        return [['cancelled'], ['expired']];
    }

    #[DataProvider('terminalStates')]
    public function test_druhy_proces_zrusi_staging_bez_databazoveho_blokovani(string $status): void
    {
        Queue::fake();
        $prefix = 'test-storage-'.Str::uuid().':';
        config(['public_reports.fixtures_enabled' => true, 'browser_audit.enabled' => true, 'browser_audit.queue_enabled' => true,
            'database.redis.cache.database' => 15, 'cache.prefix' => $prefix, 'browser_audit.socket' => '/tmp/neexistujici-browser.sock']);
        $audit = app(FixtureAudit::class)->create(['technical', 'seo'], hash('sha256', (string) Str::uuid()));
        app(FixtureAudit::class)->step($audit->id);
        $audit->refresh()->update(['public_preview_enabled' => false, 'started_at' => now()]);
        $tasks = app(BrowserTasks::class);
        $queued = $tasks->enqueue($audit->fresh(), DB::table('audit_pages')->where('audit_id', $audit->id)->value('id'), 'https://fixture.example.com/', '<h1>Test</h1>');
        $task = $tasks->claim($queued->id);
        $this->assertNotNull($task);
        $process = new Process(
            [PHP_BINARY, base_path('tests/Integration/BrowserQueue/storage.php'), $task->id, $prefix],
            base_path(),
            ['APP_ENV' => 'testing', 'DB_DATABASE' => 'allimedia_audit_test', 'DB_URL' => '', 'CACHE_STORE' => 'array', 'MAIL_MAILER' => 'array', 'QUEUE_CONNECTION' => 'sync']
        );
        $process->setTimeout(20);
        try {
            $process->start();
            $deadline = microtime(true) + 10;
            do {
                usleep(20000);
            } while (!str_contains($process->getOutput(), 'READY') && $process->isRunning() && microtime(true) < $deadline);
            $this->assertStringContainsString('READY', $process->getOutput(), $process->getErrorOutput());
            $this->assertCount(1, Storage::disk('local')->files('audits/'.$audit->id));
            $start = microtime(true);
            if ($status === 'expired') {
                $audit->update(['expires_at' => now()->subSecond()]);
                $tasks->recover();
            } else {
                $tasks->terminal($task->id, 'cancelled', 'audit_cancelled');
            }
            $this->assertLessThan(3, microtime(true) - $start, 'Staging nesmí držet SQL zámek auditu.');
            $this->assertSame(0, $process->wait(), $process->getErrorOutput());
            $this->assertSame($status, $task->fresh()->status);
            $this->assertSame(0, DB::table('browser_sessions')->count());
            $this->assertSame(0, DB::table('audit_assets')->count());
            $this->assertSame([], Storage::disk('local')->files('audits/'.$audit->id));
        } finally {
            $process->stop();
            $tasks->release($task);
            foreach (Storage::disk('local')->files('audits/'.$audit->id) as $key) {
                Storage::disk('local')->delete($key);
            }
        }
    }
}
