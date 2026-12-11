<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Audit\Audit;
use App\Modules\Audit\AuditLifecycle;
use App\Modules\Audit\AuditQuota;
use App\Modules\Reports\Http\ReportController;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): never {
    fwrite(STDERR, 'Auditní E2E selhal: '.$error::class.' '.basename($error->getFile()).':'.$error->getLine()."\n");
    exit(1);
});
if (!$app->environment('testing') || config('database.connections.pgsql.database') !== 'allimedia_audit_test' || !str_starts_with(config('database.redis.options.prefix'), 'phase3-e2e-')) {
    throw new RuntimeException('Integrační test vyžaduje oddělenou testovací databázi a Redis prefix.');
}
Artisan::call('migrate', ['--force' => true]);
$count = 0;
$check = static function (bool $ok, string $name) use (&$count): void {
    if (!$ok) {
        fwrite(STDERR, 'FAIL: '.$name."\n");
        throw new RuntimeException('Selhala integrační kontrola: '.$name);
    }
    echo 'OK '.$name."\n";
    $count++;
};
$owner = User::factory()->create(['email' => Str::uuid().'@example.test', 'role' => 'owner', 'two_factor_secret' => encrypt('test-only'), 'two_factor_confirmed_at' => now()]);
$audit = null;
try {
    $audit = app(AuditLifecycle::class)->create($owner, 'http://fixture.example.com/', ['technical', 'seo', 'aeo']);
    $check($audit->status === 'queued', 'Požadavek skutečně zařazen do Redis fronty');
    $deadline = time() + 65;
    do {
        sleep(1);
        $audit->refresh();
    } while (!in_array($audit->status, AuditLifecycle::TERMINAL, true) && time() < $deadline);
    $check($audit->status === 'completed', 'Horizon → izolovaný HTTP worker → dokončený audit (stav '.$audit->status.', důvod '.($audit->error_code ?? 'žádný').')');
    $check($audit->pages_processed === 3, 'Tři skutečně získané stránky včetně HTTP 404');
    $check($audit->sitemap_state === 'available', 'Robots.txt, sitemap index a gzip zpracované');
    $check($audit->requests_reserved === 10, 'Osm GET včetně llms.txt a dva HEAD mají Redis rezervaci');
    $checks = DB::table('audit_checks')->where('audit_id', $audit->id)->get();
    $check($checks->count() === 462, '154 modulárních kontrol na každé stránce, sdílené bez duplicity');
    $check($checks->where('rule_key', 'aeo.llms.structure')->where('status', 'info')->count() === 2, 'llms.txt prošlo izolovaným transportem a Markdown parserem');
    $check($checks->where('rule_key', 'aeo.robots.gptbot')->where('status', 'info')->count() === 2, 'Pravidla AI crawleru z reálně získaného robots.txt');
    $check($checks->where('rule_key', 'transport.dns')->where('status', 'info')->count() === 3, 'DNS agregace dorazila přes izolovaný worker');
    $check($checks->where('rule_key', 'security.nosniff')->where('status', 'pass')->count() === 3, 'Bezpečnostní hlavičky skutečných odpovědí');
    $check($checks->where('rule_key', 'structured.properties')->where('status', 'info')->count() === 1, 'Offline JSON-LD skutečně získané hlavní stránky');
    $check($checks->where('rule_key', 'http.compression')->where('status', 'info')->count() === 3, 'Identity neznamená nepodporu komprese');
    $check($checks->where('rule_key', 'images.broken')->where('status', 'warning')->count() === 1, 'HEAD potvrzuje nefunkční interní obrázek');
    $check($checks->where('rule_key', 'hreflang.reciprocal')->where('status', 'warning')->count() === 1, 'Chybějící zpětný hreflang jen mezi získanými stránkami');
    $at = static fn (string $rule, string $status) => $checks->where('rule_key', $rule)->where('status', $status);
    $check($at('seo.h1', 'warning')->count() === 1 && $at('seo.title', 'warning')->count() === 1, 'Skutečné chybějící H1 a prázdný title na kontaktu');
    $check($at('links.duplicates', 'info')->count() >= 1 && $at('links.empty', 'pass')->count() >= 1, 'Duplicitní navigace je informace a technická kotva není prázdný odkaz');
    $check($at('images.dimensions', 'warning')->count() === 2, 'Obrázky bez rezervace místa mají pouze podnět k ověření, nikoli naměřený CLS');
    $check($at('aeo.faq.empty', 'info')->count() === 1 && $at('aeo.faq.empty', 'unavailable')->count() === 1 && $at('structured.jsonld_syntax', 'warning')->count() === 1, 'Akordeon je heuristika; neplatný JSON-LD je doložen parserem a zamezí spolehlivému FAQ vyhodnocení');
    $report = app(\App\Modules\Reports\ReportDataBuilder::class)->full($audit);
    $quality = app(\App\Modules\Reports\ReportQuality::class)->build($audit, $report);
    $check(collect($quality['groups'])->where('rule', 'images.dimensions')->every(fn ($group) => $group['manual'] && $group['rank'] === 4), 'Priorita obrázků zůstává ruční ověření');
    $check($quality['insufficient_for_verdict'] > 0 && $quality['areas']['seo']['interpretation'] !== '', 'Neověřitelné výsledky jsou přiznané a skóre má výklad');
    $check(!str_contains(json_encode($checks), 'TAJEMSTVI'), 'Citlivý text není v důkazech');
    $check(DB::table('audit_discovered_urls')->where('audit_id', $audit->id)->where('reason', 'robots_disallow')->exists(), 'Odmítnutí dle robots.txt zaznamenané');
    $check(!DB::table('audit_discovered_urls')->where('audit_id', $audit->id)->where('url_hash', hash('sha256', 'http://outside.example.com/'))->exists(), 'Externí hostname nerozšiřuje scope');
    Auth::setUser($owner);
    $html = app()->call([app(ReportController::class), 'admin'], ['audit' => $audit])->render();
    $check(str_contains($html, 'fixture.example.com') && !str_contains($html, 'TAJEMSTVI'), 'HTML report z reálných výsledků, bez citlivých URL');
    $check(str_contains($html, 'Drupal') && str_contains($html, 'Detekované technologie'), 'Pasivní detekce Drupal a rozšířený report');
    file_put_contents(storage_path('app/private/phase3-report.html'), $html);
    foreach (['images.broken', 'hreflang.targets', 'metadata.title_duplicates', 'security.nosniff', 'structured.properties', 'transport.tls', 'links.known_broken'] as $rule) {
        request()->query->set('rule', $rule);
        file_put_contents(storage_path('app/private/phase3-rule-'.$rule.'.html'), app()->call([app(ReportController::class), 'admin'], ['audit' => $audit])->render());
    }
    request()->query->remove('rule');
    echo 'Celkem '.$count." end-to-end kontrol prošlo.\n";
} finally {
    if ($audit instanceof Audit) {
        app(AuditQuota::class)->release($audit);
        $audit->delete();
    }
    $owner->delete();
}
