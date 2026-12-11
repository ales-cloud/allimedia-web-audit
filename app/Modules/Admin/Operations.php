<?php

declare(strict_types=1);

namespace App\Modules\Admin;

use App\Modules\Audit\Audit;
use App\Modules\Browser\BrowserControl;
use App\Modules\Reports\Pdf\PdfReport;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

final class Operations
{
    /** @return array<string, mixed> */
    public function snapshot(int $owner): array
    {
        $services = [];
        try {
            DB::select('select 1');
            $services['Databáze'] = 'Odpovídá';
            foreach (['Plánovač' => 'scheduler:heartbeat', 'Údržba a retence' => 'maintenance:last-success', 'Browserová fronta' => 'browser:queue-heartbeat', 'PDF fronta' => 'pdf:queue-heartbeat'] as $label => $key) {
                $value = filter_var(Cache::store('redis')->get($key), FILTER_VALIDATE_INT);
                $services[$label] = $value !== false && $value <= time() && $value >= time() - 150 ? 'Aktuální heartbeat' : 'Aktuální heartbeat není doložen';
            }
            $services['Redis'] = 'Odpovídá';
        } catch (\Throwable) {
            $services['Databáze / Redis'] = 'Dostupnost nelze doložit';
        }
        foreach (['Browser worker' => ['browser_audit.enabled', config('browser_audit.socket')], 'PDF renderer' => ['pdf_reports.enabled', config('pdf_reports.socket')]] as $label => [$flag, $socket]) {
            $services[$label] = 'Vypnutý';
            if (config($flag)) {
                $reply = (new BrowserControl($socket))->request('health');
                $services[$label] = ($reply['ok'] ?? false) === true && ($reply['sandbox'] ?? false) === true ? (($reply['busy'] ?? false) ? 'Pracuje v sandboxu' : 'Připravený v sandboxu') : 'Dostupnost sandboxu není doložena';
            }
        }
        $services['Resource broker'] = config('browser_audit.live_enabled') ? 'Nastavený; dostupnost ověřuje konkrétní úloha' : 'Vypnutý';
        $services['HTTP crawler'] = config('crawler.enabled') ? 'Interní transport nastaven; dostupnost ověřuje úloha' : 'Vypnutý';
        $services['Veřejný audit / browser'] = 'Neaktivní veřejné spouštění';
        $services['E-mail'] = config('mail.default') === 'smtp' && config('mail.mailers.smtp.host') === 'mailpit' ? 'Lokální Mailpit; produkční odesílání není aktivované' : 'Doručení není testované tímto přehledem';
        $services['Placená AI a PageSpeed'] = 'Neaktivní adaptéry; žádná volání';
        $queues = [];
        foreach (['audits', 'default', 'browser-priority', 'browser', 'reports'] as $queue) {
            try {
                $queues[$queue] = Queue::connection('redis')->size($queue);
            } catch (\Throwable) {
                $queues[$queue] = null;
            }
        }
        $owned = Audit::where('user_id', $owner);
        $average = (clone $owned)->whereNotNull('started_at')->whereNotNull('completed_at')->selectRaw('avg(extract(epoch from (completed_at - started_at))) as seconds')->value('seconds');
        $signals = [];
        $alerts = [];
        $monitor = null;
        try {
            foreach (['requests', 'quota_rejections', 'server_errors', 'integration_errors', 'verification_rejections'] as $name) {
                $signals[$name] = Cache::store('redis')->get('operations:'.gmdate('YmdH').':'.$name);
            }
            $alerts = Cache::store('redis')->get('operations:alerts', []);
            $monitor = Cache::store('redis')->get('operations:last-check');
        } catch (\Throwable) {
            $signals = [];
        }
        return ['services' => $services, 'queues' => $queues, 'signals' => $signals, 'alerts' => $alerts, 'monitor_at' => $monitor,
            'counts' => (clone $owned)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status')->all(),
            'stalled' => (clone $owned)->whereNotIn('status', \App\Modules\Audit\AuditLifecycle::TERMINAL)->where('heartbeat_at', '<', now()->subMinutes(2))->count(),
            'browser' => DB::table('browser_tasks')->whereIn('audit_id', (clone $owned)->select('id'))->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status')->all(),
            'pdf' => PdfReport::whereIn('audit_id', (clone $owned)->select('id'))->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status')->all(),
            'assets_bytes' => (int) DB::table('audit_assets')->whereIn('audit_id', (clone $owned)->select('id'))->sum('size'),
            'expired_assets' => DB::table('audit_assets')->whereIn('audit_id', (clone $owned)->select('id'))->where('expires_at', '<=', now())->count(),
            'php_peak_bytes' => memory_get_peak_usage(true), 'storage_free_bytes' => disk_free_space(storage_path()) ?: null,
            'average_seconds' => $average === null ? null : round((float) $average, 2),
            'measured_at' => now()->timezone('Europe/Prague')->format('d. m. Y H:i:s')];
    }
}
