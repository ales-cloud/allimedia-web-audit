<?php

declare(strict_types=1);

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$prefix = config('database.redis.options.prefix');
if (!$app->environment('testing') || config('database.connections.pgsql.database') !== 'allimedia_audit_test'
    || config('database.redis.default.database') != 15 || !is_string($prefix) || !preg_match('/^browser-queue-[0-9]+-[0-9]+:$/D', $prefix)) {
    fwrite(STDERR, "Úklid vyžaduje vlastní izolovaný frontový prefix.\n");
    exit(1);
}
$client = Illuminate\Support\Facades\Redis::connection()->client();
if (!$client instanceof Redis || $client->getOption(Redis::OPT_PREFIX) !== $prefix) {
    exit(1);
}
// PhpRedis doplní vlastní prefix také do KEYS; nikdy nepoužíváme FLUSHDB.
$keys = $client->keys('*');
foreach ($keys as $key) {
    if (!str_starts_with($key, $prefix)) {
        exit(1);
    }
    $client->del(substr($key, strlen($prefix)));
}
echo 'OK úklid '.count($keys).' vlastních testovacích Redis klíčů'."\n";
