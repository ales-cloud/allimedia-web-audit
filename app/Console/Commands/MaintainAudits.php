<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\AuditStep;
use App\Modules\Audit\Audit;
use App\Modules\Audit\AuditLifecycle;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class MaintainAudits extends Command
{
    protected $signature = 'app:maintain-audits';
    protected $description = 'Expiruje reporty a bezpečně ukončí přerušené nebo dlouho běžící audity.';

    public function handle(AuditLifecycle $lifecycle, \App\Modules\Reports\ReportRetention $retention): int
    {
        app(\App\Modules\Browser\BrowserTasks::class)->recover();
        app(\App\Modules\Reports\Pdf\PdfTasks::class)->recover();
        Audit::where('expires_at', '<=', now())->where('status', '!=', 'expired')->limit(100)->get()->each(fn (Audit $audit) => $retention->expire($audit));
        $retention->prune();
        Audit::where('mode', 'internal')->whereNotIn('status', AuditLifecycle::TERMINAL)->where('started_at', '<', now()->subSeconds(config('audit_pipeline.max_seconds')))->limit(100)->get()
            ->each(fn (Audit $audit) => $lifecycle->finish($audit, $audit->pages_processed > 0 ? 'partial' : 'failed', 'audit_timeout'));
        Audit::where('mode', 'internal')->where('stage', '!=', 'browser')->whereNotIn('status', AuditLifecycle::TERMINAL)->where('heartbeat_at', '<', now()->subSeconds(120))->limit(100)->get()->each(function (Audit $audit): void {
            DB::transaction(function () use ($audit): void {
                Audit::whereKey($audit->id)->lockForUpdate()->firstOrFail();
                $audit->refresh();
                if (in_array($audit->status, AuditLifecycle::TERMINAL, true) || $audit->expires_at->isPast() || $audit->heartbeat_at->greaterThanOrEqualTo(now()->subSeconds(120))) {
                    return;
                }
                DB::table('audit_jobs')->where('audit_id', $audit->id)->where('status', 'running')->update(['status' => 'failed', 'error_code' => 'interrupted', 'finished_at' => now()]);
                $audit->update(['heartbeat_at' => now()]);
                AuditStep::dispatch($audit->id)->afterCommit();
            });
        });
        \Illuminate\Support\Facades\Cache::store('redis')->put('maintenance:last-success', time(), 180);
        return self::SUCCESS;
    }
}
