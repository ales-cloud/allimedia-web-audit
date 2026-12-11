<?php

declare(strict_types=1);

/** Offline přenos skutečných auditních výsledků; nikdy síťový crawl. */
use App\Models\User;
use App\Modules\Audit\Audit;
use App\Modules\Audit\FixtureAudit;
use App\Modules\Manual\ManualRequest;
use App\Modules\Manual\ManualSource;
use App\Modules\Manual\ManualWorkflow;
use App\Modules\Manual\SignedTransfer;
use App\Modules\Reports\Pdf\PdfTasks;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): never {
    fwrite(STDERR, 'Ruční E2E selhal: '.$error::class.' '.basename($error->getFile()).':'.$error->getLine().' '.($error instanceof \App\Modules\Crawling\CrawlFailure ? $error->reason : ($error instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface ? (string) $error->getStatusCode().' '.mb_substr($error->getMessage(), 0, 200) : ''))."\n");
    exit(1);
});
if (!$app->environment('testing') || config('database.connections.pgsql.database') !== 'allimedia_audit_test' || !str_starts_with(config('database.redis.options.prefix'), 'allimedia_manual_tests_')) {
    throw new RuntimeException('Vyžadována izolovaná testovací databáze a Redis prefix.');
}
Artisan::call('migrate', ['--force' => true]);
$live = getenv('MANUAL_LIVE_TEST') === '1';
if ($live) {
    require __DIR__.'/live-config.php';
} else {
    Queue::fake();
}
Http::preventStrayRequests();
$folder = base_path('.artifacts/manual-test');
$mode = $argv[1] ?? 'import';
$checks = 0;
$check = static function (bool $ok, string $name) use (&$checks): void {
    if (!$ok) {
        fwrite(STDERR, 'FAIL: '.$name."\n");
        throw new RuntimeException('FAIL: '.$name);
    }
    echo 'PASS: '.$name."\n";
    $checks++;
};
$transfer = app(SignedTransfer::class);
if ($mode === 'prepare') {
    echo "Izolovaná testovací DB připravená. Žádný audit nebyl spuštěný.\n";
    exit(0);
} elseif ($mode === 'import') {
    $pairing = json_decode(file_get_contents($folder.'/wp-public.json'), true, flags: JSON_THROW_ON_ERROR);
    $owner = User::factory()->create(['role' => 'owner', 'two_factor_secret' => encrypt('LOCAL-TEST'), 'two_factor_confirmed_at' => now()]);
    $source = $transfer->pair($owner, $pairing['source_id'], 'WordPress Docker fixture', $pairing['public_key']);
    file_put_contents($folder.'/local-state.json', json_encode(['source_id' => $source->id, 'audit_id' => null, 'owner_id' => $owner->id], JSON_THROW_ON_ERROR));
    chmod($folder.'/local-state.json', 0644);
    $json = file_get_contents($folder.'/requests.json');
    $check($transfer->import($source, $json, $live) === 1, 'Skutečný offline podpis WordPress → Laravel');
    $check($transfer->import($source, $json, $live) === 0, 'Idempotentní opakovaný import');
    if ($live) {
        $check(Queue::connection('redis')->size('audits') === 0, 'Podepsaný import nezařadil skutečný Redis job');
    } else {
        Queue::assertNothingPushed();
    }
    $check(true, 'Import nevytvořil auditní job');
    $request = ManualRequest::where('source_id', $source->id)->firstOrFail();
    file_put_contents($folder.'/local-state.json', json_encode(['source_id' => $source->id, 'audit_id' => null, 'owner_id' => $owner->id], JSON_THROW_ON_ERROR));
    chmod($folder.'/local-state.json', 0644);
    config(['public_reports.fixtures_enabled' => true, 'pdf_reports.enabled' => true]);
    if ($live) {
        app(\App\Modules\Manual\ManualApproval::class)->approve($request, $owner, 'own', 'Vlastní Docker fixture live.example.com, oprávnění pouze k lokálnímu testu.');
        $audit = app(ManualWorkflow::class)->start($request, $owner);
        file_put_contents($folder.'/local-state.json', json_encode(['source_id' => $source->id, 'audit_id' => $audit->id, 'owner_id' => $owner->id], JSON_THROW_ON_ERROR));
        $check($audit->status === 'queued', 'Explicitní schválení spustilo původní HTTP frontu');
        $until = time() + 150;
        do {
            sleep(1);
            $audit->refresh();
        } while (!in_array($audit->status, \App\Modules\Audit\AuditLifecycle::TERMINAL, true) && time() < $until);
        $check($audit->status === 'completed' && $audit->pages_processed === 2, 'Skutečný HTTPS crawler a dvě analyzované URL lokálního cíle');
        $check(DB::table('browser_tasks')->where('audit_id', $audit->id)->where('status', 'completed')->count() === 1, 'Oddělená browserová fronta dokončila jediný render');
        $check(DB::table('browser_sessions')->where('audit_id', $audit->id)->where('source', 'chromium_live')->count() === 1, 'Skutečná brokerová browserová data, nikoli offline fixture');
        $check(DB::table('audit_assets')->where('audit_id', $audit->id)->where('render_state', 'partial')->count() >= 2, 'Desktop i mobil pravdivě označené jako částečné kvůli zakázané CDN/fetch');
        $check(DB::table('audit_discovered_urls')->where('audit_id', $audit->id)->where('reason', 'robots_disallow')->exists(), 'Robots.txt omezení nebylo obejité');
        $check(DB::table('audit_checks')->where('audit_id', $audit->id)->where('status', 'pass')->exists(), 'Úspěšné kontroly zůstávají součástí skutečného reportu');
        $parts = app(\App\Modules\Reports\AI\AuditExport::class)->parts($audit, $audit->categories, 'complete');
        $check($parts !== [] && isset($parts[0]['untrusted_audit_data']['scores'], $parts[0]['untrusted_audit_data']['browser']), 'Skutečný AI JSON obsahuje uložené skóre a browser, bez API volání');
        $exportedChecks = array_merge(...array_column(array_column($parts, 'untrusted_audit_data'), 'checks'));
        $check(count($exportedChecks) === 308 && count(array_unique(array_map(static fn (array $row): string => $row['rule'].'-'.$row['page'], $exportedChecks))) === 308, 'Všech 154 pravidel na dvou URL exportovaných jednou, bez ztráty při rozdělení');
        $llmsChecks = array_filter($exportedChecks, static fn (array $row): bool => str_starts_with($row['rule'], 'aeo.llms.'));
        $check($llmsChecks !== [] && array_unique(array_column($llmsChecks, 'status')) === ['info'], 'Chybějící llms.txt je skutečně informační, nikoli závada nebo sankce');
        $scores = app(\App\Modules\Reports\Scoring\ScoreSnapshots::class)->forAudit($audit);
        $check($scores === app(\App\Modules\Reports\Scoring\ScoreSnapshots::class)->forAudit($audit) && $scores['aeo']['value'] === null && $scores['aeo']['sufficient'] === false, 'Skóre je deterministické a nedostatečné AEO podklady nevytvářejí falešné0/100');
        file_put_contents($folder.'/ai.json', json_encode($parts, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        file_put_contents($folder.'/ai.md', implode("\n\n", array_map(app(\App\Modules\Reports\AI\AuditExport::class)->markdown(...), $parts)));
    } else {
        $audit = app(FixtureAudit::class)->create(['technical', 'seo'], hash('sha256', (string) Str::uuid()));
        while (app(FixtureAudit::class)->step($audit->id)) {
        }
        $audit->refresh();
        $audit->update(['user_id' => $owner->id, 'public_preview_enabled' => false]);
        $check($request->domain === $audit->host && $audit->status === 'completed', 'Skutečné kontroly místních HTML fixtures, nikoli webový crawl');
        $request->update(['audit_id' => $audit->id]);
    }
    $limitations = $live ? 'Nejde o veřejný produkční web. CDN a fetch jsou blokované, screenshoty částečné. Lighthouse, PageSpeed a terénní data nejsou měřené.' : 'Browserové a síťové měření není součástí offline fixtures. Neprovedené kontroly nepenalizuji.';
    app(ManualWorkflow::class)->review($request, $owner, 'Při analýze jsem ověřil dostupné místní podklady. Nejde o produkční web.', $limitations);
    $quality = app(\App\Modules\Manual\ManualQuality::class);
    $check($quality->hash($audit) === $quality->hash($audit), 'Deterministický otisk kontrolovaných výsledků a pokrytí');
    $tasks = app(PdfTasks::class);
    $task = $tasks->enqueue($audit, $audit->categories);
    if ($live) {
        $until = time() + 70;
        do {
            sleep(1);
            $task->refresh();
        } while (in_array($task->status, ['queued', 'running'], true) && time() < $until);
    } else {
        $task = $tasks->claim($task->id, $task->queue_token);
        $tasks->run($task);
    }
    $task->refresh();
    $check($task->status === 'completed', 'Skutečné privátní PDF z izolovaného Chromia ('.$task->status.' / '.($task->error_code ?? 'bez chyby').')');
    file_put_contents($folder.'/report.html', app(\App\Modules\Reports\Pdf\PdfDocument::class)->html($audit->fresh(), $audit->categories));
    chmod($folder.'/report.html', 0644);
    file_put_contents($folder.'/report.pdf', Storage::disk('local')->get($tasks->key($task)));
    chmod($folder.'/report.pdf', 0644);
    $manifest = app(ManualWorkflow::class)->manifest($request->fresh(), $owner, $task->id);
    $validPayload = json_decode($manifest['payload'], true, flags: JSON_THROW_ON_ERROR);
    $invalid = [];
    foreach (['domain', 'request_id', 'coverage', 'approval', 'pdf', 'schema', 'time', 'unknown'] as $case) {
        $data = $validPayload;
        match ($case) {
            'domain' => $data['domain'] = 'attacker.com',
            'request_id' => $data['request_id'] = (string) Str::uuid(),
            'coverage' => $data['coverage']['technical'] = 101,
            'approval' => $data['owner_approval']['status'] = 'unreviewed',
            'pdf' => $data['pdf_status'] = 'unavailable',
            'schema' => $data['schema'] = 'allimedia.manual.results.99',
            'time' => $data['owner_approval']['reviewed_at'] = now()->subDay()->toIso8601String(),
            'unknown' => $data['email'] = 'forbidden@example.test',
        };
        $invalid[$case] = $transfer->sign($data);
    }
    file_put_contents($folder.'/invalid-results.json', json_encode($invalid, JSON_THROW_ON_ERROR));
    chmod($folder.'/invalid-results.json', 0644);
    $legacy = $validPayload;
    $legacy['schema'] = 'allimedia.manual.results.1';
    foreach (['coverage', 'pdf_status', 'report_sha256', 'owner_approval'] as $field) {
        unset($legacy[$field]);
    }
    file_put_contents($folder.'/legacy-result.json', json_encode($transfer->sign($legacy), JSON_THROW_ON_ERROR));
    chmod($folder.'/legacy-result.json', 0644);
    file_put_contents($folder.'/result.json', json_encode($manifest, JSON_THROW_ON_ERROR));
    chmod($folder.'/result.json', 0644);
    file_put_contents($folder.'/local-public.json', json_encode(['public_key' => $transfer->publicKey()], JSON_THROW_ON_ERROR));
    chmod($folder.'/local-public.json', 0644);
    file_put_contents($folder.'/local-state.json', json_encode(['source_id' => $source->id, 'audit_id' => $audit->id, 'owner_id' => $owner->id], JSON_THROW_ON_ERROR));
    chmod($folder.'/local-state.json', 0644);
    Http::assertNothingSent();
    $check(true, 'Žádné HTTP nebo AI požadavky během přenosu a vyhodnocení fixtures');
} elseif ($mode === 'erase') {
    $state = json_decode(file_get_contents($folder.'/local-state.json'), true);
    $source = ManualSource::findOrFail($state['source_id']);
    $transfer->import($source, file_get_contents($folder.'/erasures.json'), true);
    $check(ManualRequest::where('source_id', $source->id)->count() === 0, 'Podepsaný WordPress výmaz předaný lokálnímu enginu');
    $audit = Audit::findOrFail($state['audit_id']);
    $check($audit->status === 'expired' && $audit->host === '[odstraněno]', 'Lokální nálezy a doména bezpečně expirované');
    $check(DB::table('audit_assets')->where('audit_id', $audit->id)->count() === 0, 'Výmaz odstranil i lokální privátní PDF');
} elseif ($mode === 'cleanup') {
    $state = json_decode(file_get_contents($folder.'/local-state.json'), true);
    $audit = Audit::find($state['audit_id']);
    if ($audit !== null) {
        if (!in_array($audit->status, \App\Modules\Audit\AuditLifecycle::TERMINAL, true)) {
            app(\App\Modules\Audit\AuditLifecycle::class)->finish($audit, 'cancelled');
        }
        app(\App\Modules\Reports\ReportRetention::class)->expire($audit);
        $audit->delete();
    }
    ManualSource::whereKey($state['source_id'])->delete();
    User::whereKey($state['owner_id'])->delete();
} else {
    throw new RuntimeException('Neplatný testovací režim.');
}
echo $checks." kontrol prošlo.\n";
