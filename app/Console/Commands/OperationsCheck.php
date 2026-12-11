<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Admin\Operations;
use App\Modules\Integrations\Leads\ErasureLedger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class OperationsCheck extends Command
{
    protected $signature = 'app:operations-check';
    protected $description = 'Interní stavové kódy bez e-mailu a osobních údajů; tři opakované závady vyvolají upozornění.';

    public function handle(Operations $operations, ErasureLedger $ledger): int
    {
        $issues = [];
        try {
            $data = $operations->snapshot(0);
            if (Artisan::call('horizon:status') !== 0) {
                $issues[] = 'horizon_unavailable';
            }
            foreach ($data['services'] as $service => $state) {
                if (str_contains($state, 'není doložen') || str_contains($state, 'nelze doložit')) {
                    if (($service === 'Browserová fronta' && !config('browser_audit.enabled'))
                        || ($service === 'PDF fronta' && !config('pdf_reports.enabled'))) {
                        continue;
                    }
                    $issues[] = 'service_'.substr(hash('sha256', $service), 0, 12);
                }
            }
            if ($data['storage_free_bytes'] === null || $data['storage_free_bytes'] < config('production.minimum_disk_bytes')) {
                $issues[] = 'disk_capacity';
            }
            if (max(array_map(fn ($n): int => (int) $n, $data['queues'])) >= config('production.queue_warning')) {
                $issues[] = 'queue_backlog';
            }
            if (\App\Modules\Audit\Audit::whereNotIn('status', \App\Modules\Audit\AuditLifecycle::TERMINAL)->where('heartbeat_at', '<', now()->subMinutes(2))->exists()) {
                $issues[] = 'stalled_audits';
            }
            if ($ledger->required()) {
                $registry = $ledger->read();
                $state = DB::table('lead_sync_state')->where('id', 1)->first();
                if ($state->ledger_id !== $registry['id'] || (int) $state->revision !== $registry['head'] || $state->generation !== $registry['generation'] || !$ledger->allowsAccess()) {
                    $issues[] = 'privacy_lineage_mismatch';
                }
            }
            $previous = Cache::store('redis')->get('operations:previous-issues', []);
            $active = [];
            foreach ($issues as $issue) {
                $active[$issue] = min(3, ($previous[$issue] ?? 0) + 1);
            }
            Cache::store('redis')->put('operations:previous-issues', $active, 250);
            $alerts = array_keys(array_filter($active, fn (int $count): bool => $count >= 3));
            Cache::store('redis')->put('operations:alerts', $alerts, 250);
            Cache::store('redis')->put('operations:last-check', time(), 250);
            $this->line(json_encode(['state' => $issues === [] ? 'ok' : 'degraded', 'issues' => $issues, 'alerts' => $alerts], JSON_THROW_ON_ERROR));
            return $alerts === [] ? self::SUCCESS : self::FAILURE;
        } catch (\Throwable) {
            $this->error('operations_dependencies_unavailable');
            return self::FAILURE;
        }
    }
}
