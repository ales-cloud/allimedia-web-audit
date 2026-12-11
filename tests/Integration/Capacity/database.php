<?php

declare(strict_types=1);

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.connections.pgsql.database' => 'allimedia_audit_test']);
\Illuminate\Support\Facades\DB::purge('pgsql');
if (\Illuminate\Support\Facades\DB::selectOne('select current_database() as name')->name !== 'allimedia_audit_test') {
    throw new RuntimeException('Pilot dovoluje pouze izolovanou testovací DB.');
}
$start = hrtime(true);
\Illuminate\Support\Facades\DB::transaction(function (): void {
    \Illuminate\Support\Facades\DB::statement("SET LOCAL statement_timeout = '500ms'");
    \Illuminate\Support\Facades\DB::select('select pg_sleep(0.2)');
});
echo json_encode(['methodology' => 'Jeden kontrolovaný lokální SQL sleep200ms, limit500ms; žádné zápisy ani neomezená zátěž.',
    'elapsed_ms' => (hrtime(true) - $start) / 1000000], JSON_THROW_ON_ERROR).PHP_EOL;
