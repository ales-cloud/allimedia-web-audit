<?php

declare(strict_types=1);

use App\Modules\Audit\Data\PageSnapshot;
use App\Modules\Audit\FixtureAudit;
use App\Modules\Audit\AuditResultStore;
use App\Modules\Browser\BrowserSnapshotClient;
use App\Modules\Browser\BrowserResultStore;
use App\Modules\Checks\Shared\RuleCatalog;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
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
config(['public_reports.fixtures_enabled' => true]);
$checks = 0;
$check = static function (bool $value, string $name) use (&$checks): void {
    if (!$value) {
        throw new RuntimeException($name);
    }
    echo 'OK '.$name."\n";
    $checks++;
};
$audit = app(FixtureAudit::class)->create(['technical', 'seo'], hash('sha256', (string) Str::uuid()));
try {
    app(FixtureAudit::class)->step($audit->id);
    $page = DB::table('audit_pages')->where('audit_id', $audit->id)->first();
    $client = app(BrowserSnapshotClient::class);
    $good = $client->render('https://fixture.example.com/', file_get_contents(base_path('tests/Fixtures/Browser/responsive.html')));
    $check(count($good->viewports) === 2, 'Dvě skutečná vykreslení desktop/mobile');
    $check($good->viewports[1]['measurement']['overflow_px'] === 0, 'Responzivní fixture bez přetékání');
    $check($good->viewports[0]['accessibility']['violations'] === [], 'Responzivní fixture bez automatických axe porušení');
    $noisy = $client->render('https://fixture.example.com/', file_get_contents(base_path('tests/Fixtures/Browser/noisy.html')), ['desktop']);
    $check(isset($noisy->viewports[0]['files']['preview_screenshot']), 'Velké PNG má bezpečný náhled místo selhání měření');
    $check(strlen($noisy->viewports[0]['files']['preview_screenshot']) <= 524288 && $noisy->viewports[0]['width'] === 1440, 'Náhled do 512 KiB zachovává metadata původního viewportu');
    $alternate = $client->render('https://fixture.example.com/', file_get_contents(base_path('tests/Fixtures/Browser/responsive.html')), ['mobile_small', 'tablet'], true);
    $check($alternate->viewports[0]['width'] === 375 && $alternate->viewports[1]['width'] === 768, 'Další skutečné viewporty 375 a 768 px');
    $check(isset($alternate->viewports[0]['files']['full_screenshot'], $alternate->viewports[1]['files']['full_screenshot']), 'Omezené skutečné celostránkové PNG');
    $bad = $client->render('https://fixture.example.com/', file_get_contents(base_path('tests/Fixtures/Browser/problems.html')));
    $check($bad->viewports[1]['measurement']['overflow_px'] > 0, 'Skutečné mobilní přetékání');
    $check($bad->viewports[1]['measurement']['small_text'] > 0 && $bad->viewports[1]['measurement']['small_targets'] > 0, 'Naměřený drobný text a dotykové cíle');
    $ids = array_column($bad->viewports[1]['accessibility']['violations'], 'id');
    $check(in_array('label', $ids, true) && in_array('button-name', $ids, true) && in_array('color-contrast', $ids, true), 'axe: popisky, názvy a kontrast');
    $check($bad->viewports[1]['network']['blocked'] >= 4, 'Iframe, CSS, script, image a dynamické požadavky blokované');
    $check($good->viewports[0]['metrics']['ttfb_ms'] === null && $good->viewports[0]['metrics']['inp_ms'] === null, 'Žádné vymyšlené TTFB ani INP');
    app(BrowserResultStore::class)->save($audit, $page->id, $bad);
    app(BrowserResultStore::class)->save($audit, $page->id, $bad);
    $check(DB::table('browser_sessions')->where('audit_id', $audit->id)->count() === 1 && DB::table('audit_assets')->where('audit_id', $audit->id)->count() >= 2, 'Idempotentní privátní uložení');
    $facts = json_decode(Crypt::decryptString($page->analysis), true, 32, JSON_THROW_ON_ERROR);
    $facts['browser'] = $bad->facts();
    foreach ((new RuleCatalog())->all() as $rule) {
        if (str_starts_with($rule->id(), 'browser.')) {
            app(AuditResultStore::class)->check($audit, $page->id, $rule->evaluate(new PageSnapshot('https://fixture.example.com/', 200, [], '', facts: $facts)));
        }
    }
    $check(DB::table('audit_checks')->where('audit_page_id', $page->id)->where('rule_key', 'browser.mobile.overflow_px')->value('status') === 'warning', 'Integrace do původních výsledků');
    foreach (['http://127.0.0.1/', 'file:///etc/passwd', 'https://allimedia.cz/', 'https://fixture.example.com/?token=x'] as $url) {
        try {
            $client->render($url, '<h1>Test</h1>', ['mobile']);
            $check(false, 'Nebezpečné zadání nesmí projít');
        } catch (App\Modules\Crawling\CrawlFailure) {
            $check(true, 'Nebezpečné zadání odmítnuté');
        }
    }
    $flood = '<meta name="viewport" content="width=device-width"><body><script>for(let i=0;i<100;i++){let img=new Image;img.src="https://fixture.example.com/"+i;document.body.append(img)}</script>';
    try {
        $client->render('https://fixture.example.com/', $flood, ['mobile']);
        $check(false, 'Záplava nesmí projít');
    } catch (App\Modules\Crawling\CrawlFailure) {
        $check(true, 'Požadavkový rozpočet ukončí resource flood');
    }
    $started = microtime(true);
    try {
        $client->render('https://fixture.example.com/', '<body><script>setTimeout(()=>{while(true){}},100)</script>', ['mobile']);
        $check(false, 'Zaseknutý JavaScript nesmí projít');
    } catch (App\Modules\Crawling\CrawlFailure $exception) {
        echo 'Ukončení zaseknuté relace: '.$exception->reason.', '.round(microtime(true) - $started, 1)." s.\n";
        $check($exception->reason === 'browser_timeout' && microtime(true) - $started < 35, 'Tvrdý timeout ukončí JavaScript i procesní skupinu');
    }
    $recover = $client->render('https://fixture.example.com/', '<h1>Obnova</h1>', ['desktop']);
    $check(count($recover->viewports) === 1, 'Worker se zotaví po selhání relace');
    foreach ($bad->viewports as $viewport) {
        Storage::disk('local')->put('phase7-'.$viewport['key'].'.png', $viewport['files']['screenshot']);
    }
    $sessions = app(App\Modules\Browser\BrowserReport::class)->sessions($audit);
    $assets = array_values(array_filter(app(App\Modules\Browser\BrowserReport::class)->assets($audit), fn ($a) => $a['type'] === 'screenshot'));
    $html = Illuminate\Support\Facades\Blade::render('<x-layout title="Browserové důkazy | Allimedia"><div class="mx-auto max-w-6xl px-5 py-8"><h1 class="font-display text-2xl font-semibold">Skutečné lokální browserové důkazy</h1><x-browser-report :sessions="$sessions" :assets="$assets" :audit-id="$auditId" /></div></x-layout>', ['sessions' => $sessions, 'assets' => $assets, 'auditId' => $audit->id]);
    Storage::disk('local')->put('phase7-browser-report.html', $html);
    Storage::disk('local')->put('phase7-browser-assets.json', json_encode($assets, JSON_THROW_ON_ERROR));
    echo "Celkem {$checks} skutečných browserových integračních kontrol; žádné externí požadavky.\n";
} catch (Throwable $exception) {
    fwrite(STDERR, 'Browserová integrace selhala: '.($exception instanceof App\Modules\Crawling\CrawlFailure ? $exception->reason : $exception::class)."\n");
    $failed = true;
} finally {
    foreach (DB::table('audit_assets')->where('audit_id', $audit->id)->get() as $asset) {
        Storage::disk('local')->delete($asset->private_key);
    }
    $audit->delete();
}
if ($failed ?? false) {
    exit(1);
}
