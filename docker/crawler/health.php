<?php

declare(strict_types=1);

require '/worker/vendor/autoload.php';
$response = (new App\Modules\Crawling\Runtime\UnixRpcClient('/run/crawler/worker.sock', 2))->call(['operation' => 'ping']);
exit(($response['status'] ?? '') === 'ok' ? 0 : 1);
