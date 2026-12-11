<?php

declare(strict_types=1);

use App\Modules\Audit\Audit;
use App\Modules\Audit\FixtureAudit;
use App\Modules\Browser\BrowserControl;
use App\Modules\Browser\BrowserTask;
use App\Modules\Browser\BrowserTasks;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (!$app->environment('testing') || config('database.connections.pgsql.database') !== 'allimedia_audit_test' || config('database.redis.default.database') != 15) {
    throw new RuntimeException('Vyžadováno izolované testovací prostředí.');
}
Artisan::call('migrate', ['--force' => true]);
config(['public_reports.fixtures_enabled' => true, 'browser_audit.enabled' => true, 'browser_audit.queue_enabled' => true, 'browser_audit.live_enabled' => false]);
$checks = 0;
$ids = [];
$manager = app('queue');
$tasks = app(BrowserTasks::class);
$check = static function (bool $ok, string $name) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException($name);
    }
    echo 'OK '.$name."\n";
    $checks++;
};
$wait = static function (Closure $condition, int $seconds = 15): void {
    $deadline = microtime(true) + $seconds;
    do {
        if ($condition()) {
            return;
        }
        usleep(100000);
    } while (microtime(true) < $deadline);
    throw new RuntimeException('Vypršel limit čekání integračního testu.');
};
$make = static function (?string $hold = null, ?string $html = null, bool $dispatch = true) use (&$ids, $manager, $tasks): BrowserTask {
    Queue::fake();
    $audit = app(FixtureAudit::class)->create(['technical', 'seo'], hash('sha256', (string) Str::uuid()));
    $ids[] = $audit->id;
    app(FixtureAudit::class)->step($audit->id);
    $audit->refresh()->update(['public_preview_enabled' => false, 'started_at' => now()]);
    $page = DB::table('audit_pages')->where('audit_id', $audit->id)->value('id');
    // Testovací prodleva musí být uložená před doručením jobu.
    $task = $tasks->enqueue($audit->fresh(), $page, 'https://fixture.example.com/', $html ?? file_get_contents(base_path('tests/Fixtures/Browser/responsive.html')));
    if ($hold !== null) {
        $input = $task->input;
        $input['test_hold'] = $hold;
        $task->update(['input' => $input]);
    }
    $tasks->await($audit->fresh(), 'completed', null);
    Queue::swap($manager);
    if ($dispatch) {
        App\Jobs\BrowserTaskJob::dispatch($task->id);
    }
    return $task;
};

try {
    $check(!in_array('browser', config('horizon.defaults.supervisor-1.queue'), true), 'Horizon HTTP nepřebírá browserovou frontu');
    $queued = $make(dispatch: false);
    $tasks->terminal($queued->id, 'cancelled', 'audit_cancelled');
    App\Jobs\BrowserTaskJob::dispatch($queued->id);
    usleep(1000000);
    $check($queued->fresh()->status === 'cancelled' && $queued->fresh()->attempts === 0, 'Zrušená čekající úloha se po doručení do Redis nespustí');
    foreach (['preparing', 'rendering', 'performance', 'accessibility', 'screenshot'] as $phase) {
        $task = $make($phase);
        $wait(function () use ($task, $phase): bool {
            $health = app(BrowserControl::class)->request('health', $task->id, (string) Str::uuid());
            return $task->fresh()->status === $phase && ($health['busy'] ?? false) === true && ($health['phase'] ?? '') === $phase;
        });
        $current = $task->fresh();
        $wrong = app(BrowserControl::class)->request('cancel', $task->id, (string) Str::uuid());
        $check(($wrong['ok'] ?? false) === false, 'Cizí fence nezastaví relaci ve fázi '.$phase);
        $start = microtime(true);
        $tasks->terminal($task->id, 'cancelled', 'audit_cancelled');
        $wait(fn () => !Cache::store('redis')->lock('browser-render-slot', 60, $current->fence)->isOwnedByCurrentProcess());
        $check(microtime(true) - $start < 5 && $task->fresh()->status === 'cancelled', 'Skutečné zrušení a úklid procesní skupiny: '.$phase);
        $check(DB::table('browser_sessions')->where('audit_id', $task->audit_id)->count() === 0 && Storage::disk('local')->files('audits/'.$task->audit_id) === [], 'Žádné částečné artefakty: '.$phase);
    }
    $first = $make('rendering');
    $wait(fn () => $first->fresh()->status === 'rendering');
    $second = $make();
    usleep(1000000);
    $check($second->fresh()->status === 'queued', 'Dva PHP konzumenti sdílejí jediný rendererový slot');
    $tasks->terminal($first->id, 'cancelled', 'audit_cancelled');
    $wait(fn () => $second->fresh()->status === 'completed', 20);
    $check(DB::table('browser_sessions')->where('audit_id', $second->audit_id)->count() === 1, 'Čekající úloha po zrušení úspěšně dokončena');
    $check(is_int($second->fresh()->resources['cpu_usec']) && $second->fresh()->resources['cpu_usec'] > 0 && $second->fresh()->resources['memory_peak_sampled_bytes'] > 0, 'Skutečná spotřeba CPU a vzorkovaná RAM cgroup');
    App\Jobs\BrowserTaskJob::dispatch($second->id);
    usleep(1000000);
    $check($second->fresh()->attempts === 1 && DB::table('browser_sessions')->where('audit_id', $second->audit_id)->count() === 1, 'Duplicitní Redis doručení neopakuje vykreslení');
    $crash = $make('performance');
    $wait(fn () => $crash->fresh()->status === 'performance');
    $reply = app(BrowserControl::class)->request('test_crash', $crash->id, $crash->fresh()->fence);
    $check(($reply['ok'] ?? false) === true && ($reply['killed'] ?? 0) > 0, 'Skutečný pád vlastního hlavního procesu Chromia');
    $wait(fn () => $crash->fresh()->status === 'failed', 20);
    $check($crash->fresh()->input === null, 'Pád Chromia ukončí úlohu bez opakování');
    $expired = $make('rendering');
    $wait(fn () => $expired->fresh()->status === 'rendering');
    Audit::findOrFail($expired->audit_id)->update(['expires_at' => now()->subSecond()]);
    $tasks->recover();
    $check($expired->fresh()->status === 'expired' && DB::table('browser_sessions')->where('audit_id', $expired->audit_id)->count() === 0, 'Expirace během relace nedovolí opožděný zápis');
    $timeout = $make(html: '<body><script>setTimeout(()=>{while(true){}},100)</script>');
    $wait(fn () => $timeout->fresh()->status === 'failed', 40);
    $check($timeout->fresh()->error_code === 'browser_timeout', 'Tvrdý timeout frontové relace odstraní procesní skupinu');
    $success = $make();
    $wait(fn () => $success->fresh()->status === 'completed', 20);
    $wait(fn () => Audit::findOrFail($success->audit_id)->status === 'completed');
    $check(Audit::findOrFail($success->audit_id)->status === 'completed', 'Worker se po pádu a timeoutu obnoví a dokončí audit');
    $owner = App\Models\User::factory()->create(['role' => 'owner']);
    foreach ($ids as $id) {
        Audit::whereKey($id)->update(['user_id' => $owner->id]);
    }
    $paginator = BrowserTask::whereIn('audit_id', $ids)->orderBy('created_at')->simplePaginate(25);
    $html = view('admin.browser-tasks', ['tasks' => $paginator, 'counts' => [], 'labels' => App\Modules\Browser\BrowserTaskPresentation::STATES,
        'presentation' => new App\Modules\Browser\BrowserTaskPresentation(), 'selected' => '', 'worker' => 'Připravený', 'queue' => 'Worker odpovídá', 'broker' => 'Živý transport vypnutý'])->render();
    Storage::disk('local')->put('phase7c-browser-tasks.html', $html);
    $owner->delete();
    echo "Celkem {$checks} skutečných kontrol browserové fronty; žádné veřejné síťové požadavky.\n";
} catch (Throwable $exception) {
    fwrite(STDERR, 'Frontová integrace selhala: '.$exception->getMessage()."\n");
    $failed = true;
} finally {
    Queue::swap($manager);
    foreach ($ids as $id) {
        $tasks->stopAudit($id);
        foreach (Storage::disk('local')->files('audits/'.$id) as $path) {
            Storage::disk('local')->delete($path);
        }
        Audit::whereKey($id)->delete();
    }
}
exit(($failed ?? false) ? 1 : 0);
