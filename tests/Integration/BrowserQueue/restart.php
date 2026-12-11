<?php

declare(strict_types=1);

use App\Modules\Audit\Audit;
use App\Modules\Audit\FixtureAudit;
use App\Modules\Browser\BrowserControl;
use App\Modules\Browser\BrowserTask;
use App\Modules\Browser\BrowserTasks;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $exception): never {
    fwrite(STDERR, 'Test restartu selhal: '.$exception->getMessage()."\n");
    exit(1);
});
if (!$app->environment('testing') || config('database.connections.pgsql.database') !== 'allimedia_audit_test' || config('database.redis.default.database') != 15) {
    throw new RuntimeException('Vyžadováno izolované testovací prostředí.');
}
config(['public_reports.fixtures_enabled' => true, 'browser_audit.enabled' => true, 'browser_audit.queue_enabled' => true, 'browser_audit.live_enabled' => false]);
$mode = $argv[1] ?? '';
$file = 'phase7c-restart.json';
if ($mode === 'prepare') {
    Artisan::call('migrate', ['--force' => true]);
    $manager = app('queue');
    Queue::fake();
    $audit = app(FixtureAudit::class)->create(['technical', 'seo'], hash('sha256', (string) Str::uuid()));
    app(FixtureAudit::class)->step($audit->id);
    $audit->refresh()->update(['public_preview_enabled' => false, 'started_at' => now()]);
    $task = app(BrowserTasks::class)->enqueue($audit->fresh(), DB::table('audit_pages')->where('audit_id', $audit->id)->value('id'), 'https://fixture.example.com/', file_get_contents(base_path('tests/Fixtures/Browser/responsive.html')));
    $input = $task->input;
    $input['test_hold'] = 'performance';
    $task->update(['input' => $input]);
    app(BrowserTasks::class)->await($audit->fresh(), 'completed', null);
    Storage::disk('local')->put($file, json_encode(['audit' => $audit->id, 'task' => $task->id], JSON_THROW_ON_ERROR));
    Queue::swap($manager);
    App\Jobs\BrowserTaskJob::dispatch($task->id);
    $deadline = microtime(true) + 15;
    do {
        app(BrowserTasks::class)->recover();
        $health = app(BrowserControl::class)->request('health', $task->id, (string) Str::uuid());
        if ($task->fresh()->status === 'performance' && ($health['busy'] ?? false) === true) {
            echo "OK běžící relace připravená pro skutečný restart\n";
            exit(0);
        }
        usleep(100000);
    } while (microtime(true) < $deadline);
    throw new RuntimeException('Relace před restartem nebyla ověřena; stav '.$task->fresh()->status.'.');
}
if (!Storage::disk('local')->exists($file)) {
    exit($mode === 'cleanup' ? 0 : 1);
}
$data = json_decode(Storage::disk('local')->get($file), true, 8, JSON_THROW_ON_ERROR);
$task = BrowserTask::findOrFail($data['task']);
try {
    if ($mode !== 'cleanup') {
        $deadline = microtime(true) + 70;
        do {
            app(BrowserTasks::class)->recover();
            $task->refresh();
            if (in_array($task->status, BrowserTask::TERMINAL, true)) {
                break;
            }
            usleep(500000);
        } while (microtime(true) < $deadline);
        if ($task->status !== 'failed' || $task->attempts !== 1 || DB::table('browser_sessions')->where('audit_id', $task->audit_id)->exists()
            || Storage::disk('local')->files('audits/'.$task->audit_id) !== []) {
            throw new RuntimeException('Restart nesmí zanechat běžící úlohu ani neúplné artefakty; stav '.$task->status.', pokusy '.$task->attempts.'.');
        }
        echo 'OK skutečný '.$mode.'; stav failed, jeden pokus, žádné neúplné soubory'."\n";
    }
} finally {
    app(BrowserTasks::class)->stopAudit($task->audit_id);
    $task->refresh();
    if ($task->fence !== null && (app(BrowserControl::class)->request('cancel', $task->id, $task->fence)['ok'] ?? false) === true) {
        app(BrowserTasks::class)->release($task);
    }
    foreach (Storage::disk('local')->files('audits/'.$task->audit_id) as $path) {
        Storage::disk('local')->delete($path);
    }
    Audit::whereKey($task->audit_id)->delete();
    Storage::disk('local')->delete($file);
}
