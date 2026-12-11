<?php

declare(strict_types=1);

use App\Modules\Audit\FixtureAudit;
use App\Modules\Browser\BrowserControl;
use App\Modules\Reports\Pdf\PdfDocument;
use App\Modules\Reports\Pdf\PdfRenderer;
use App\Modules\Reports\Pdf\PdfTasks;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (!$app->environment('testing') || config('database.connections.pgsql.database') !== 'allimedia_audit_test'
    || config('database.redis.options.prefix') !== 'allimedia_phase8_pdf_tests_') {
    throw new RuntimeException('Vyžadována izolovaná testovací databáze.');
}
Artisan::call('migrate', ['--force' => true]);
$queueManager = app('queue');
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
$audit = app(FixtureAudit::class)->create(['seo','aeo'], hash('sha256', (string)Str::uuid()));
$folder = 'pdf-integration-'.Str::uuid();
$exit = 0;
try {
    while (app(FixtureAudit::class)->step($audit->id)) {
    }
    $audit->refresh();
    $page = Illuminate\Support\Facades\DB::table('audit_pages')->where('audit_id', $audit->id)->orderBy('created_at')->orderBy('id')->first();
    $facts = App\Modules\Audit\AuditRelationships::facts($page->analysis);
    $organization = hash('sha256', 'phase8-organization');
    $person = hash('sha256', 'phase8-person');
    $product = hash('sha256', 'phase8-product');
    $facts['aeo_entities']['graph'] = ['nodes' => [
        ['id' => $organization, 'types' => ['Organization'], 'conflict' => true],
        ['id' => $person, 'types' => ['Person']],
        ['id' => $product, 'types' => ['Product']],
    ], 'edges' => [['source' => $person, 'target' => $organization, 'relation' => 'publisher', 'local' => true]]];
    $facts['aeo_entities']['conflicts'] = 1;
    Illuminate\Support\Facades\DB::table('audit_pages')->where('id', $page->id)->update(['analysis' => Illuminate\Support\Facades\Crypt::encryptString(json_encode($facts, JSON_THROW_ON_ERROR))]);
    Storage::disk('local')->put('phase8-report.html', app()->call([app(App\Modules\Reports\Http\ReportController::class), 'admin'], ['audit' => $audit])->render());
    $html = app(PdfDocument::class)->html($audit, ['seo']);
    $renderer = app(PdfRenderer::class);
    $pdf = $renderer->render($html, (string)Str::uuid(), (string)Str::uuid(), static fn () => null);
    $check(str_starts_with($pdf['bytes'], '%PDF-'), 'Skutečné PDF z izolovaného Chromia');
    Storage::disk('local')->put($folder.'/report.pdf', $pdf['bytes']);
    $path = Storage::disk('local')->path($folder.'/report.pdf');
    $text = new Process(['pdftotext','-layout',$path,'-']);
    $text->mustRun();
    foreach (['Audit webu','Co funguje dobře','Jednoduché vysvětlení','Nezávislé ověření','Doporučené řešení','Metodika'] as $phrase) {
        $check(str_contains(mb_strtolower(preg_replace('/\s+/u', '', $text->getOutput())), mb_strtolower(preg_replace('/\s+/u', '', $phrase))), 'Český text PDF: '.$phrase);
    }
    $info = new Process(['pdfinfo',$path]);
    $info->mustRun();
    preg_match('/Pages:\s+(\d+)/', $info->getOutput(), $pageCount);
    $check(str_contains($info->getOutput(), 'A4') && (int) ($pageCount[1] ?? 0) >= 2, 'Vícestránkový report A4');
    $fonts = new Process(['pdffonts',$path]);
    $fonts->mustRun();
    echo $fonts->getOutput();
    $check(str_contains($fonts->getOutput(), 'Inter') && str_contains($fonts->getOutput(), 'Jakarta'), 'Lokálně vložené Inter a Plus Jakarta Sans');
    $image = new Process(['pdftoppm','-f','1','-singlefile','-scale-to','1000','-png',$path,Storage::disk('local')->path($folder.'/cover')]);
    $image->mustRun();
    $check(Storage::disk('local')->size($folder.'/cover.png') > 10000, 'Nebílá titulní stránka a původní logo');
    copy(Storage::disk('local')->path($folder.'/cover.png'), storage_path('app/pdf-cover-test.png'));
    foreach (['<script>fetch("http://127.0.0.1/")</script>','<img src="http://169.254.169.254/latest/meta-data">','<img src="file:///etc/passwd">','<iframe src="http://postgres/">','<style>@import "http://redis/";</style>','<style>body{background:url(//localhost/x)}</style>','<div onclick="alert(1)">Test</div>','<a href="javascript:alert(1)">Test</a>','<meta http-equiv="refresh" content="0;url=http://127.0.0.1">'] as $unsafe) {
        try {
            $renderer->render($unsafe, (string)Str::uuid(), (string)Str::uuid(), static fn () => null);
            throw new RuntimeException('Nebezpečný PDF vstup prošel.');
        } catch (App\Modules\Crawling\CrawlFailure) {
            $check(true, 'Nedůvěryhodný PDF zdroj odmítnutý');
        }
    }
    $control = new BrowserControl(config('pdf_reports.socket'));
    $cancelled = false;
    try {
        $renderer->render($html, (string)Str::uuid(), (string)Str::uuid(), function () use ($control, &$cancelled): void {
            if (($control->request('health')['busy'] ?? false) === true) {
                $cancelled = true;
                throw new RuntimeException('Zrušení testu');
            }
        });
    } catch (RuntimeException) {
    }
    $check($cancelled, 'Přerušení skutečně probíhajícího rendereru uzavřením IPC');
    $ready = false;
    for ($i = 0;$i < 50;$i++) {
        usleep(100000);
        if (($control->request('health')['busy'] ?? true) === false) {
            $ready = true;
            break;
        }
    }
    $check($ready, 'Ukončení vlastních procesů a obnova rendereru po přerušení');
    $tasks = app(PdfTasks::class);
    $queued = $tasks->enqueue($audit, ['seo']);
    $task = $tasks->claim($queued->id, $queued->queue_token);
    $tasks->run($task);
    $task->refresh();
    $check($task->status === 'completed' && $task->asset_id !== null, 'Životní cyklus PDF s reálným rendererem a privátním uložením');
    $check(Storage::disk('local')->exists($tasks->key($task)), 'Privátní PDF soubor odpovídá fencing tokenu');
    Queue::swap($queueManager);
    $check(Queue::connection('redis')->size('reports') === 0, 'Vlastní testovací Redis fronta je před pilotem prázdná');
    $queued = $tasks->enqueue($audit, ['aeo']);
    $lost = Queue::connection('redis')->pop('reports');
    $check($lost !== null, 'Zařazená úloha existuje ve skutečném Redisu');
    $lost->delete();
    $queued->update(['dispatched_at' => now()->subSeconds(31)]);
    $tasks->recover();
    $check(Queue::connection('redis')->size('reports') === 1, 'Údržba obnovila ztracenou zprávu po SQL záznamu');
    $workerCommand = ['php', 'artisan', 'queue:work', 'redis', '--queue=reports', '--once', '--tries=1', '--timeout=45'];
    (new Process($workerCommand, base_path(), timeout: 55))->mustRun();
    $queued->refresh();
    $check($queued->status === 'completed' && Queue::connection('redis')->size('reports') === 0, 'Skutečný Redis konzument dokončil obnovenou úlohu PDF');
    $check($tasks->enqueue($audit, ['aeo'])->id === $queued->id && Queue::connection('redis')->size('reports') === 0, 'Opakované spuštění nevytváří další PDF ani Redis úlohu');

    $retry = $tasks->enqueue($audit, ['seo'], 'technical');
    $discarded = Queue::connection('redis')->pop('reports') ?? throw new RuntimeException('Chybí zpráva testovaného PDF.');
    $discarded->delete();
    $interrupted = $tasks->claim($retry->id, $retry->queue_token);
    Storage::disk('local')->put($tasks->key($interrupted), '%PDF-nedokončený-test');
    $interrupted->update(['started_at' => now()->subSeconds(61)]);
    $tasks->recover();
    $check($retry->fresh()->status === 'failed' && !Storage::disk('local')->exists($tasks->key($interrupted)), 'Obnova ukončila přerušený pokus a odstranila nedokončené PDF');
    $tasks->enqueue($audit, ['seo'], 'technical');
    (new Process($workerCommand, base_path(), timeout: 55))->mustRun();
    $retry->refresh();
    $check($retry->status === 'completed' && $retry->fence !== $interrupted->fence, 'Nový proces konzumenta dokončil řízený pokus s novým fence');
    $audit->update(['expires_at' => now()->subSecond()]);
    app(App\Modules\Reports\ReportRetention::class)->expire($audit);
    $check(!Storage::disk('local')->exists($tasks->key($task)), 'Skutečné smazání PDF po expiraci');
    $check(!Storage::disk('local')->exists($tasks->key($queued)), 'Retence odstraní také výsledek skutečné fronty');
    $check(!Storage::disk('local')->exists($tasks->key($retry)), 'Retence odstraní také dokončený opakovaný pokus');
    echo 'PDF integrační kontroly: '.$checks."\n";
} catch (Throwable $exception) {
    fwrite(STDERR, 'PDF test selhal: '.$exception->getMessage()."\n");
    $exit = 1;
} finally {
    Storage::disk('local')->deleteDirectory($folder);
    Storage::disk('local')->deleteDirectory('audits/'.$audit->id);
    $audit->delete();
}
exit($exit);
