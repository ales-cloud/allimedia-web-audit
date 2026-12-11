<?php

declare(strict_types=1);

use App\Modules\Audit\Audit;
use App\Modules\Audit\FixtureAudit;
use App\Modules\Reports\Pdf\PdfTasks;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$exit = 0;
try {
    if (!$app->environment('testing') || config('database.connections.pgsql.database') !== 'allimedia_audit_test'
        || config('database.redis.options.prefix') !== 'allimedia_phase8_pdf_tests_') {
        throw new RuntimeException('Vyžadována izolovaná testovací DB a vlastní Redis prefix.');
    }
    $cache = Cache::store('redis');
    if (($argv[1] ?? '') === 'outage') {
        $heartbeat = filter_var($cache->get('scheduler:heartbeat'), FILTER_VALIDATE_INT);
        if ($heartbeat === false || $heartbeat > time() || $heartbeat < time() - 90) {
            throw new RuntimeException('Plánovač před zastavením neposkytl skutečný heartbeat.');
        }
        $cache->forget('scheduler:heartbeat');
        $cache->forget('maintenance:last-success');
        Queue::fake();
        config(['public_reports.fixtures_enabled' => true]);
        $audit = app(FixtureAudit::class)->create(['seo'], hash('sha256', (string) Str::uuid()));
        while (app(FixtureAudit::class)->step($audit->id)) {
        }
        $audit->refresh();
        $tasks = app(PdfTasks::class);
        $queued = $tasks->enqueue($audit, ['seo']);
        $task = $tasks->claim($queued->id, $queued->queue_token);
        Storage::disk('local')->put(app(PdfTasks::class)->key($task), '%PDF-nedokončený-test');
        $audit->update(['expires_at' => now()->subSecond()]);
        try {
            app(PdfTasks::class)->guard($task);
            throw new LogicException('Expirovaný audit byl přijatý.');
        } catch (App\Modules\Crawling\CrawlFailure) {
        }
        $cache->put('phase8:maintenance-audit', $audit->id, 300);
        if ($cache->get('scheduler:heartbeat') !== null || $cache->get('maintenance:last-success') !== null) {
            throw new RuntimeException('Zastavený scheduler byl nesprávně označený jako dostupný.');
        }
        echo "OK skutečně zastavený scheduler, chybějící heartbeat a zákaz zápisu po expiraci\n";
    } elseif (($argv[1] ?? '') === 'recovery') {
        $audit = Audit::findOrFail($cache->get('phase8:maintenance-audit'));
        $task = App\Modules\Reports\Pdf\PdfReport::where('audit_id', $audit->id)->firstOrFail();
        if ($audit->status !== 'expired' || $task->status !== 'failed'
            || Storage::disk('local')->exists(app(PdfTasks::class)->key($task))
            || filter_var($cache->get('scheduler:heartbeat'), FILTER_VALIDATE_INT) === false || filter_var($cache->get('maintenance:last-success'), FILTER_VALIDATE_INT) === false) {
            throw new RuntimeException('Návrat scheduleru neobnovil retenci a úklid.');
        }
        Storage::disk('local')->deleteDirectory('audits/'.$audit->id);
        $audit->delete();
        $cache->forget('phase8:maintenance-audit');
        echo "OK skutečný restart scheduleru obnovil heartbeat, expiraci a úklid rozpracovaného PDF\n";
    } else {
        throw new RuntimeException('Neznámý krok pilotu.');
    }
} catch (Throwable $exception) {
    fwrite(STDERR, 'Pilot údržby selhal: '.$exception->getMessage()."\n");
    $exit = 1;
}
exit($exit);
