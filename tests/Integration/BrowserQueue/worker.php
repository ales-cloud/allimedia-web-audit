<?php

declare(strict_types=1);

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $exception): never {
    fwrite(STDERR, 'Testovací konzument selhal: '.$exception::class."\n");
    exit(1);
});
if (!$app->environment('testing') || config('database.connections.pgsql.database') !== 'allimedia_audit_test' || config('database.redis.default.database') != 15) {
    throw new RuntimeException('Vyžadováno izolované prostředí fronty.');
}
config(['browser_audit.enabled' => true, 'browser_audit.queue_enabled' => true, 'browser_audit.live_enabled' => false, 'browser_audit.queue_worker' => true]);
Illuminate\Support\Facades\Artisan::call('queue:work', ['connection' => 'redis', '--queue' => 'browser-priority,browser', '--sleep' => 1, '--tries' => 40, '--timeout' => 45, '--memory' => 192, '--max-time' => 240]);
