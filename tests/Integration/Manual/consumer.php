<?php

declare(strict_types=1);

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): never {
    fwrite(STDERR, 'Testovací konzument selhal: '.$error::class."\n");
    exit(1);
});
require __DIR__.'/live-config.php';
$queue = $argv[1] ?? '';
if (!in_array($queue, ['audits', 'browser-priority,browser', 'reports'], true)) {
    throw new RuntimeException('Neplatná testovací fronta.');
}
Illuminate\Support\Facades\Artisan::call('queue:work', ['connection' => 'redis', '--queue' => $queue, '--sleep' => 1, '--tries' => 3, '--timeout' => 75, '--memory' => 192, '--max-time' => 900]);
