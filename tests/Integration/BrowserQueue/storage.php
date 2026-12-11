<?php

declare(strict_types=1);

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $exception): never {
    fwrite(STDERR, 'Test stagingu selhal: '.$exception::class."\n");
    exit(1);
});
if (!$app->environment('testing') || config('database.connections.pgsql.database') !== 'allimedia_audit_test') {
    throw new RuntimeException('Vyžadováno izolované prostředí.');
}
config(['browser_audit.enabled' => true, 'browser_audit.queue_enabled' => true, 'browser_audit.viewports.desktop' => [1, 1], 'cache.prefix' => $argv[2], 'database.redis.cache.database' => 15]);
$task = App\Modules\Browser\BrowserTask::findOrFail($argv[1]);
$audit = App\Modules\Audit\Audit::findOrFail($task->audit_id);
$png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';
$observation = App\Modules\Browser\BrowserObservation::fromWire(['schema' => 1, 'source' => 'chromium_snapshot', 'engine' => '156.0.8078.4', 'measured_at' => '2026-10-12T10:00:00.000Z',
    'sandbox' => ['verified' => true, 'namespace' => true, 'seccomp' => true], 'viewports' => [['key' => 'desktop', 'width' => 1, 'height' => 1,
        'measurement' => array_fill_keys(['overflow_px', 'offscreen', 'small_text', 'small_targets', 'oversized_images', 'overflowing_forms', 'sampled_elements', 'document_height'], 0),
        'network' => ['requested' => 1, 'successful' => 1, 'blocked' => 0, 'script_errors' => 0],
        'accessibility' => ['version' => '4.11.0', 'violations' => [], 'incomplete' => [], 'passes' => [], 'inapplicable' => []], 'screenshot' => $png, 'full_screenshot' => $png]]]);
$guards = 0;
try {
    app(App\Modules\Browser\BrowserResultStore::class)->save($audit, $task->audit_page_id, $observation, function () use ($task, &$guards): void {
        if (++$guards === 3) {
            echo "READY\n";
            flush();
            $deadline = microtime(true) + 10;
            while (!in_array($task->fresh()->status, App\Modules\Browser\BrowserTask::TERMINAL, true) && microtime(true) < $deadline) {
                usleep(20000);
            }
        }
        app(App\Modules\Browser\BrowserTasks::class)->guard($task->id, $task->fence, 'saving');
    }, prefix: app(App\Modules\Browser\BrowserTasks::class)->artifactPrefix($task));
    throw new RuntimeException('Zápis nesměl dokončit.');
} catch (App\Modules\Crawling\CrawlFailure $exception) {
    if ($exception->reason !== 'browser_task_stale') {
        throw $exception;
    }
    echo "OK opožděný zápis odmítnut a staging uklizen\n";
}
