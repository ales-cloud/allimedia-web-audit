<?php

declare(strict_types=1);

use App\Modules\Audit\AuditQuota;
use App\Modules\Audit\FixtureAudit;
use App\Modules\Browser\BrowserResourceBroker;
use App\Modules\Browser\BrowserResultStore;
use App\Modules\Browser\BrowserSnapshotClient;
use App\Modules\Crawling\CrawlFailure;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (!$app->environment('testing') || config('database.connections.pgsql.database') !== 'allimedia_audit_test') {
    throw new RuntimeException('Vyžadována izolovaná testovací databáze.');
}
Artisan::call('migrate', ['--force' => true]);
Queue::fake();
config(['public_reports.fixtures_enabled' => true, 'browser_audit.external_resource_hosts' => ['cdn.fixture.test', 'private.fixture.test', 'ula.fixture.test', 'mapped.fixture.test', 'metadata.fixture.test'],
    'audit_pipeline.domain_hour' => 100, 'audit_pipeline.max_requests' => 100, 'audit_pipeline.max_bytes' => 33554432,
    'audit_pipeline.host_minute' => 600, 'audit_pipeline.server_minute' => 600]);
$checks = 0;
$check = static function (bool $value, string $name) use (&$checks): void {
    if (!$value) {
        throw new RuntimeException($name);
    }
    echo 'OK '.$name."\n";
    $checks++;
};
$audit = app(FixtureAudit::class)->create(['technical'], hash('sha256', (string) Str::uuid()));
try {
    app(FixtureAudit::class)->step($audit->id);
    $audit->refresh()->update(['host' => 'fixture.test', 'registered_domain' => 'fixture.test', 'public_preview_enabled' => false,
        'robots_state' => 'available', 'robots_policy' => ['state' => 'available', 'rules' => [['allow' => false, 'path' => '/browser/denied']]]]);
    $quota = app(AuditQuota::class);
    $quota->admit($audit->id, 'fixture.test');
    $preflight = (new BrowserResourceBroker($audit))->fetch(['url' => 'https://fixture.test/browser/good', 'type' => 'document', 'method' => 'GET']);
    $check(($preflight['status'] ?? null) === 200, 'Broker HTML preflight: '.($preflight['error'] ?? 'OK'));
    $client = app(BrowserSnapshotClient::class);
    $good = $client->renderLive($audit, 'https://fixture.test/browser/good');
    $check($good->source === 'chromium_live' && count($good->viewports) === 2, 'Živý broker skutečně vykreslil desktop i mobil');
    echo json_encode(array_map(static fn ($v) => ['state' => $v['render_state'], 'network' => $v['network']], $good->viewports), JSON_THROW_ON_ERROR)."\n";
    $check(array_column($good->viewports, 'render_state') === ['complete', 'complete'], 'Načtené dokumenty, CSS, JS, obrázky a fonty označené úplně');
    foreach ($good->viewports as $viewport) {
        $check($viewport['network']['successful'] >= 7 && isset($viewport['network']['types']['font'], $viewport['network']['types']['script'], $viewport['network']['types']['image']), 'Skutečné požadavky všech povolených typů');
        $check($viewport['network']['transferred_bytes'] > $viewport['network']['decoded_bytes'] && $viewport['network']['decoded_bytes'] > 10000, 'Skutečné HTTP a tělové bajty, nikoli vymyšlená síťová metrika');
    }
    $full = $client->renderLive($audit, 'https://fixture.test/browser/start', ['mobile_small'], true);
    $check(isset($full->viewports[0]['files']['full_screenshot']), 'Živý celostránkový screenshot');
    $check($full->viewports[0]['render_state'] === 'complete' && $full->viewports[0]['network']['types']['document'] === 2, 'Skutečný hlavní redirect vykreslený přes nové brokerové rezervace');
    $partial = $client->renderLive($audit, 'https://fixture.test/browser/security', ['mobile']);
    $check($partial->viewports[0]['render_state'] === 'partial' && $partial->viewports[0]['network']['blocked'] >= 7, 'SSRF, nepovolená CDN a JS požadavky vedou k částečnému vykreslení');
    $types = $partial->viewports[0]['network']['types'];
    $check(isset($types['websocket'], $types['fetch'], $types['xhr']), 'Skutečný WebSocket, fetch a XHR zachycené a blokované');
    $limits = $client->renderLive($audit, 'https://fixture.test/browser/limits', ['mobile']);
    $check($limits->viewports[0]['render_state'] === 'partial' && $limits->viewports[0]['network']['blocked'] >= 3, 'Velké CSS, pomalý a nekonečný zdroj ukončené');
    $bad = $client->renderLive($audit, 'https://fixture.test/browser/problems', ['mobile']);
    $check($bad->viewports[0]['measurement']['overflow_px'] > 0 && $bad->viewports[0]['measurement']['navigation_hidden'] > 0, 'Mobilní přetékání a skrytá navigace skutečně naměřené');
    $check($bad->viewports[0]['measurement']['covered_targets'] > 0 && $bad->viewports[0]['measurement']['tight_spacing'] > 0, 'Geometrie překrytých a těsných dotykových cílů');
    $violations = $bad->viewports[0]['accessibility']['violations'];
    $check(array_filter($violations, static fn ($v) => $v['wcag'] !== [] && $v['elements'] !== []) !== [], 'axe mapuje skutečné WCAG tagy a elementovou geometrii');
    $page = DB::table('audit_pages')->where('audit_id', $audit->id)->first();
    app(BrowserResultStore::class)->save($audit, $page->id, $good);
    $check(DB::table('audit_assets')->where('audit_id', $audit->id)->where('render_state', 'complete')->count() >= 2, 'Privátní PNG mají skutečný stav vykreslení a čas');
    $broker = new BrowserResourceBroker($audit, ['cdn.fixture.test']);
    $check(($broker->fetch(['url' => 'https://cdn.fixture.test/browser/good', 'type' => 'document', 'method' => 'GET'])['error'] ?? '') === 'resource_out_of_scope', 'Povolení CDN neumožní externí HTML crawling');
    $check(($broker->fetch(['url' => 'https://fixture.test/browser/denied.css', 'type' => 'stylesheet', 'method' => 'GET'])['error'] ?? '') === 'robots_disallow', 'Robots zákaz respektovaný pro podzdroje');
    $font = $broker->fetch(['url' => 'https://fixture.test/browser/font-redirect.woff2', 'type' => 'font', 'method' => 'GET']);
    $fontBody = base64_decode($font['body_base64'] ?? '', true);
    $check(($font['status'] ?? null) === 200 && is_string($fontBody) && str_starts_with($fontBody, 'wOF2')
        && ($font['http_bytes'] ?? 0) > strlen($fontBody), 'Přesměrovaný font bezpečně načtený s novou rezervací a skutečnými bajty obou HTTP pokusů');
    file_get_contents('http://93.184.216.3/reset');
    $audit->update(['host' => 'rebind.fixture.test']);
    $rebind = new BrowserResourceBroker($audit);
    $first = $rebind->fetch(['url' => 'https://rebind.fixture.test/browser/style.css', 'type' => 'stylesheet', 'method' => 'GET']);
    $second = $rebind->fetch(['url' => 'https://rebind.fixture.test/browser/style.css', 'type' => 'stylesheet', 'method' => 'GET']);
    $check(($first['status'] ?? null) === 200 && ($second['error'] ?? '') === 'blocked_ip', 'Skutečný DNS rebinding: první připnutá IP funguje, další privátní odpověď blokovaná');
    $audit->update(['host' => 'fixture.test']);
    $quota->release($audit);
    $check(($broker->fetch(['url' => 'https://fixture.test/browser/style.css', 'type' => 'stylesheet', 'method' => 'GET'])['error'] ?? '') === 'quota_denied', 'Broker nemůže obejít sdílenou Redis rezervaci');
    $quota->admit($audit->id, 'fixture.test');
    config(['audit_pipeline.max_requests' => 1]);
    $limited = new BrowserResourceBroker($audit);
    $one = $limited->fetch(['url' => 'https://fixture.test/browser/style.css', 'type' => 'stylesheet', 'method' => 'GET']);
    $two = $limited->fetch(['url' => 'https://fixture.test/browser/style.css', 'type' => 'stylesheet', 'method' => 'GET']);
    $check(($one['status'] ?? null) === 200 && ($two['error'] ?? '') === 'quota_denied', 'Stejný Redis počet požadavků platí i pro browser');
    config(['audit_pipeline.max_requests' => 100]);
    try {
        $client->renderLive($audit, 'https://fixture.test/browser/flood', ['mobile']);
        $check(false, 'Záplava nesmí projít');
    } catch (CrawlFailure) {
        $check(true, 'Živá záplava ukončená na limitu požadavků');
    }
    $recover = $client->render('https://fixture.test/', '<h1>Obnova offline</h1>', ['mobile']);
    $check($recover->source === 'chromium_snapshot', 'Offline režim funkční i po selhání živého browseru');
    // Lokální server ukládá pouze testovací důkazy, nikdy reálné cílové weby.
    $hits = json_decode(file_get_contents('http://93.184.216.2/browser-hits'), true, 32, JSON_THROW_ON_ERROR);
    $check(array_filter($hits, static fn ($h) => $h['cookie'] || $h['authorization'] || in_array($h['host'], ['private.fixture.test', 'ula.fixture.test', 'mapped.fixture.test', 'metadata.fixture.test', 'unapproved.fixture.test'], true)) === [], 'Žádný interní HTTP zásah ani předání cookies nebo autorizace');
    foreach ([['172.30.85.2', 80], ['fc00:85::2', 80], ['172.30.85.2', 5432], ['172.30.85.2', 6379]] as [$host, $port]) {
        $socket = stream_socket_client('tcp://'.(str_contains($host, ':') ? '['.$host.']' : $host).':'.$port, $errno, $error, 1);
        $check($socket !== false, 'Honeypot skutečně dostupný ověřovacímu driveru '.$port);
        fclose($socket);
    }
    foreach ($good->viewports as $viewport) {
        Storage::disk('local')->put('phase7b-'.$viewport['key'].'.png', $viewport['files']['screenshot']);
    }
    $sessions = app(App\Modules\Browser\BrowserReport::class)->sessions($audit);
    $assets = array_values(array_filter(app(App\Modules\Browser\BrowserReport::class)->assets($audit), fn ($a) => $a['type'] === 'screenshot'));
    $html = Illuminate\Support\Facades\Blade::render('<x-layout title="Živé důkazy | Allimedia"><div class="mx-auto max-w-6xl px-5 py-8"><h1 class="font-display text-2xl font-semibold">Lokální živé vykreslení</h1><x-browser-report :sessions="$sessions" :assets="$assets" :audit-id="$auditId" /></div></x-layout>', ['sessions' => $sessions, 'assets' => $assets, 'auditId' => $audit->id]);
    Storage::disk('local')->put('phase7b-browser-report.html', $html);
    Storage::disk('local')->put('phase7b-browser-assets.json', json_encode($assets, JSON_THROW_ON_ERROR));
    echo "Celkem {$checks} skutečných integračních kontrol živého brokeru; pouze lokální Docker fixtures.\n";
} catch (Throwable $exception) {
    fwrite(STDERR, 'Živá integrace selhala: '.($exception instanceof CrawlFailure ? $exception->reason : $exception->getMessage())."\n");
    $failed = true;
} finally {
    app(AuditQuota::class)->release($audit);
    foreach (DB::table('audit_assets')->where('audit_id', $audit->id)->get() as $asset) {
        Storage::disk('local')->delete($asset->private_key);
    }
    $audit->delete();
}
if ($failed ?? false) {
    exit(1);
}
