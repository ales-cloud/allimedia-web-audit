<?php

declare(strict_types=1);

namespace App\Modules\Browser;

use App\Jobs\BrowserTaskJob;
use App\Modules\Audit\Audit;
use App\Modules\Audit\AuditLifecycle;
use App\Modules\Crawling\CrawlFailure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use App\Modules\Reports\PrivateArtifacts;
use Illuminate\Support\Str;

final class BrowserTasks
{
    public function __construct(private PrivateArtifacts $artifacts)
    {
    }

    public function enqueue(Audit $audit, string $pageId, string $url, string $html, int $priority = 0): ?BrowserTask
    {
        if (!config('browser_audit.enabled') || !config('browser_audit.queue_enabled') || !in_array('technical', $audit->categories, true) || $audit->public_preview_enabled
            || strlen($html) > config('browser_audit.max_input_bytes') || !in_array($priority, [0, 1], true)) {
            return null;
        }
        return DB::transaction(function () use ($audit, $pageId, $url, $html, $priority): ?BrowserTask {
            $current = Audit::whereKey($audit->id)->lockForUpdate()->firstOrFail();
            DB::table('browser_queue_state')->where('id', 1)->lockForUpdate()->first();
            $existing = BrowserTask::where('audit_id', $audit->id)->first();
            if ($existing !== null) {
                return $existing;
            }
            if (DB::table('browser_sessions')->where('audit_id', $audit->id)->exists()) {
                return null;
            }
            if (BrowserTask::whereIn('status', BrowserTask::ACTIVE)->count() >= config('browser_audit.max_pending')
                || !DB::table('audit_pages')->where('audit_id', $audit->id)->where('id', $pageId)->exists()
                || !app(BrowserAttemptGate::class)->reserve($current)) {
                return null;
            }
            $deadline = now()->addSeconds(config('browser_audit.queue_wait_seconds'));
            if ($deadline->greaterThan($current->started_at->addSeconds(config('audit_pipeline.max_seconds')))) {
                $deadline = $current->started_at->addSeconds(config('audit_pipeline.max_seconds'));
            }
            $task = new BrowserTask();
            $task->fill(['audit_id' => $audit->id, 'audit_page_id' => $pageId, 'status' => 'queued', 'priority' => $priority,
                'input' => ['url' => $url, 'html' => config('browser_audit.live_enabled') ? '' : $html, 'live' => (bool) config('browser_audit.live_enabled')],
                'deadline_at' => $deadline,
            ])->save();
            DB::afterCommit(fn () => $this->dispatch($task));
            return $task;
        });
    }

    private function dispatch(BrowserTask $task): void
    {
        if (!BrowserTask::whereKey($task->id)->where('status', 'queued')->where('dispatches', '<', 3)->update(['dispatches' => DB::raw('dispatches + 1'), 'dispatched_at' => now()])) {
            return;
        }
        try {
            BrowserTaskJob::dispatch($task->id, (int) $task->priority);
        } catch (\Throwable) {
            // Trvalá evidence umožní bezpečné opětovné doručení pouze UUID.
        }
    }

    public function claim(string $id): ?BrowserTask
    {
        if (!config('browser_audit.enabled') || !config('browser_audit.queue_enabled')) {
            return null;
        }
        $task = BrowserTask::find($id);
        if ($task === null || $task->status !== 'queued') {
            return null;
        }
        $token = (string) Str::uuid();
        if (!$this->slot($token)->get()) {
            return null;
        }
        try {
            $claimed = DB::transaction(function () use ($task, $token): ?BrowserTask {
                $audit = Audit::whereKey($task->audit_id)->lockForUpdate()->firstOrFail();
                $current = BrowserTask::whereKey($task->id)->lockForUpdate()->first();
                if ($current === null || $current->status !== 'queued' || $current->attempts !== 0 || !$this->activeAudit($audit)
                    || $current->deadline_at->lessThan(now()->addSeconds(40))) {
                    return null;
                }
                $current->update(['status' => 'preparing', 'fence' => $token, 'attempts' => 1, 'started_at' => now(), 'heartbeat_at' => now(), 'lease_until' => now()->addSeconds(60)]);
                return $current;
            });
            if ($claimed !== null) {
                return $claimed;
            }
        } catch (\Throwable $exception) {
            $this->slot($token)->release();
            throw $exception;
        }
        $this->slot($token)->release();
        return null;
    }

    public function guard(string $id, string $fence, ?string $phase = null): BrowserTask
    {
        $task = BrowserTask::find($id);
        if ($task === null) {
            throw new CrawlFailure('browser_task_stale');
        }
        return DB::transaction(function () use ($task, $fence, $phase): BrowserTask {
            $audit = Audit::whereKey($task->audit_id)->lockForUpdate()->firstOrFail();
            $current = BrowserTask::whereKey($task->id)->lockForUpdate()->firstOrFail();
            if (!hash_equals((string) $current->fence, $fence) || !in_array($current->status, BrowserTask::PHASES, true)
                || $current->lease_until === null || $current->lease_until->isPast() || $current->deadline_at->isPast() || !$this->activeAudit($audit)
                || !$this->slot($fence)->isOwnedByCurrentProcess()) {
                throw new CrawlFailure('browser_task_stale');
            }
            $current->update(['status' => in_array($phase, BrowserTask::PHASES, true) ? $phase : $current->status, 'heartbeat_at' => now()]);
            $audit->update(['heartbeat_at' => now()]);
            return $current;
        });
    }

    private function activeAudit(Audit $audit): bool
    {
        return !in_array($audit->status, AuditLifecycle::TERMINAL, true) && $audit->expires_at->isFuture()
            && $audit->started_at !== null && $audit->started_at->addSeconds(config('audit_pipeline.max_seconds'))->isFuture()
            && app(\App\Modules\Manual\ManualRegistry::class)->allowsAudit($audit);
    }

    public function terminal(string $id, string $status, string $code, ?string $fence = null): void
    {
        $task = BrowserTask::find($id);
        if ($task === null) {
            return;
        }
        $changed = DB::transaction(function () use ($task, $status, $code, $fence): bool {
            Audit::whereKey($task->audit_id)->lockForUpdate()->firstOrFail();
            $current = BrowserTask::whereKey($task->id)->lockForUpdate()->firstOrFail();
            if (!in_array($status, ['failed', 'cancelled', 'expired'], true) || in_array($current->status, BrowserTask::TERMINAL, true)
                || ($fence !== null && !hash_equals((string) $current->fence, $fence))) {
                return false;
            }
            $current->update(['status' => $status, 'error_code' => $code, 'finished_at' => now(), 'input' => null,
                'duration_ms' => $current->started_at === null ? null : min(1000000, (int) $current->started_at->diffInMilliseconds(now()))]);
            return true;
        });
        if ($changed) {
            $task->refresh();
            $this->stop($task);
            $this->finalize($task->audit_id);
        }
    }

    private function stop(BrowserTask $task): void
    {
        if ($task->fence === null) {
            return;
        }
        $reply = app(BrowserControl::class)->request('cancel', $task->id, $task->fence);
        // Bez potvrzení úklidu nedáme slot jinému auditu; vyprší jeho krátká lease.
        if (($reply['ok'] ?? false) === true) {
            $this->slot($task->fence)->release();
        }
        $this->cleanup($task);
    }

    public function release(BrowserTask $task): void
    {
        if ($task->fence !== null) {
            $this->slot($task->fence)->release();
        }
    }

    public function stopAudit(string $auditId, string $status = 'cancelled'): void
    {
        foreach (BrowserTask::where('audit_id', $auditId)->whereIn('status', BrowserTask::ACTIVE)->pluck('id') as $id) {
            $this->terminal($id, $status, $status === 'expired' ? 'audit_expired' : 'audit_cancelled');
        }
    }

    public function await(Audit $audit, string $status, ?string $code): bool
    {
        return DB::transaction(function () use ($audit, $status, $code): bool {
            $current = Audit::whereKey($audit->id)->lockForUpdate()->firstOrFail();
            if (!$this->activeAudit($current) || !BrowserTask::where('audit_id', $audit->id)->whereIn('status', BrowserTask::ACTIVE)->exists()) {
                return false;
            }
            $scope = $current->scope;
            $scope['http_completion'] = ['status' => $status, 'code' => $code];
            $current->update(['stage' => 'browser', 'scope' => $scope, 'heartbeat_at' => now()]);
            return true;
        });
    }

    public function finalize(string $auditId): void
    {
        DB::transaction(function () use ($auditId): void {
            $audit = Audit::whereKey($auditId)->lockForUpdate()->first();
            if ($audit === null || !$this->activeAudit($audit) || $audit->stage !== 'browser'
                || BrowserTask::where('audit_id', $auditId)->whereIn('status', BrowserTask::ACTIVE)->exists()) {
                return;
            }
            $completion = $audit->scope['http_completion'] ?? [];
            app(AuditLifecycle::class)->finish($audit, in_array($completion['status'] ?? '', ['completed', 'partial', 'failed'], true) ? $completion['status'] : 'partial', $completion['code'] ?? null);
        });
    }

    public function recover(): void
    {
        foreach (BrowserTask::whereIn('status', BrowserTask::ACTIVE)->lazyById(100) as $task) {
            $audit = Audit::find($task->audit_id);
            if ($audit === null) {
                continue;
            }
            if (!$this->activeAudit($audit)) {
                $this->terminal($task->id, $audit->expires_at->isPast() || $audit->status === 'expired' ? 'expired' : 'cancelled', 'audit_inactive');
            } elseif ($task->deadline_at->isPast() || ($task->lease_until !== null && $task->lease_until->isPast())) {
                $this->terminal($task->id, 'failed', $task->status === 'queued' ? 'browser_queue_timeout' : 'browser_lease_expired');
            } elseif ($task->status === 'queued' && ($task->dispatched_at === null || $task->dispatched_at->lessThan(now()->subSeconds(30)))) {
                $this->dispatch($task);
            }
        }
        foreach (BrowserTask::whereIn('status', ['failed', 'cancelled', 'expired'])->whereNotNull('fence')->whereNull('artifacts_cleaned_at')->lazyById(100) as $task) {
            if ($task->lease_until !== null && $task->lease_until->isFuture()) {
                $this->stop($task);
            } else {
                $this->cleanup($task);
            }
        }
        foreach (Audit::where('stage', 'browser')->whereNotIn('status', AuditLifecycle::TERMINAL)->lazyById(100) as $audit) {
            $this->finalize($audit->id);
        }
    }

    public function artifactPrefix(BrowserTask $task): string
    {
        return 'browser-'.$task->id.'-'.$task->fence.'-';
    }

    private function cleanup(BrowserTask $task): void
    {
        if ($task->fence === null || $task->fresh()?->status === 'completed') {
            return;
        }
        $prefix = 'audits/'.$task->audit_id.'/'.$this->artifactPrefix($task);
        $lock = $this->artifacts->lockDirectory($task->audit_id);
        if ($lock === null) {
            return;
        }
        try {
            $files = $lock === false ? [] : $this->artifacts->files($task->audit_id);
            if ($files === null) {
                return;
            }
            // Při souběhu s rozpracovaným zápisem bude úklid pokračovat v další údržbě.
            $cleaned = true;
            foreach ($files as $key) {
                if (str_starts_with($key, $prefix) && str_ends_with($key, '.png')) {
                    $cleaned = $this->artifacts->delete($task->audit_id, $key) && $cleaned;
                }
            }
            if ($cleaned && ($task->lease_until === null || !$task->lease_until->isFuture())) {
                $task->update(['artifacts_cleaned_at' => now()]);
            }
        } finally {
            if (is_resource($lock)) {
                fclose($lock);
            }
        }
    }

    private function slot(string $token): \Illuminate\Cache\Lock
    {
        $store = Cache::store('redis')->getStore();
        assert($store instanceof \Illuminate\Cache\RedisStore);
        $lock = $store->lock('browser-render-slot', 60, $token);
        assert($lock instanceof \Illuminate\Cache\Lock);
        return $lock;
    }
}
