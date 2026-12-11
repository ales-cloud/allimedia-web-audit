<?php

declare(strict_types=1);

use App\Modules\Audit\Audit;
use App\Modules\Integrations\AI\BudgetLedger;
use App\Modules\Integrations\AI\PriceCatalog;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (!$app->environment('testing') || config('database.connections.pgsql.database') !== 'allimedia_audit_test') {
    throw new RuntimeException('Rezervační test vyžaduje oddělenou testovací databázi.');
}
config(['ai.allowed_modes' => ['admin'], 'ai.allowed_models' => ['fixture'],
    'ai.prices' => ['version' => 'fixture.1', 'valid_from' => now()->subDay()->format('Y-m-d'), 'valid_until' => now()->addDay()->format('Y-m-d'), 'models' => ['fixture' => ['input' => 1000000, 'output' => 2000000]]]]);
$audit = Audit::findOrFail($argv[1]);
echo "READY\n";
flush();
$row = app(BudgetLedger::class)->reserve($audit, 'admin', 'fixture', 'fixture.1', app(PriceCatalog::class)->model('fixture'), 1000, 500, $argv[2]);
echo $row->status."\n";
