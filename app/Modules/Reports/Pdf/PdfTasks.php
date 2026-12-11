<?php

declare(strict_types=1);

namespace App\Modules\Reports\Pdf;

use App\Jobs\PdfReportJob;
use App\Modules\Audit\Audit;
use App\Modules\Crawling\CrawlFailure;
use App\Modules\Reports\PrivateArtifacts;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class PdfTasks
{
    public function __construct(private PrivateArtifacts $artifacts)
    {
    }

    /** @param list<string> $packages */
    public function enqueue(Audit $audit, array $packages, string $variant = 'client'): PdfReport
    {
        abort_unless(config('pdf_reports.enabled'), 503, 'Izolovaný PDF export není aktivní.');
        sort($packages);
        abort_unless(in_array($variant, ['client', 'technical'], true), 422);
        return DB::transaction(function () use ($audit, $packages, $variant): PdfReport {
            $current = Audit::whereKey($audit->id)->lockForUpdate()->firstOrFail();
            abort_unless($this->eligible($current), 409, 'PDF vyžaduje dokončený a neexpirovaný audit.');
            abort_unless($packages !== [] && count(array_unique($packages)) === count($packages) && array_diff($packages, $current->categories) === [], 422);
            app(\App\Modules\Reports\Scoring\ScoreSnapshots::class)->forAudit($current);
            DB::table('pdf_queue_state')->where('id', 1)->lockForUpdate()->first();
            $hash = $this->selectionHash($current, $packages, $variant);
            $existing = PdfReport::where('audit_id', $current->id)->where('selection_hash', $hash)->lockForUpdate()->first();
            if ($existing !== null && $existing->status !== 'failed') {
                return $existing;
            }
            abort_if(PdfReport::whereIn('status', PdfReport::ACTIVE)->count() >= config('pdf_reports.max_pending'), 429, 'PDF fronta je nyní plná.');
            if ($existing !== null) {
                abort_unless($this->cleanupFailed($existing), 503, 'Privátní úložiště nyní nelze uklidit. Zkuste to později.');
            }
            $window = $this->queueWindow($current);
            abort_unless($this->hasTimeToClaim($window['deadline_at']), 409, 'Audit vyprší dříve, než lze PDF bezpečně zpracovat.');
            $task = $existing ?? new PdfReport(['audit_id' => $current->id, 'selection_hash' => $hash, 'packages' => $packages, 'variant' => $variant]);
            $task->fill($window + ['queue_recovered' => false])->save();
            $this->schedule($task);
            return $task;
        });
    }

    /** @return array<string, mixed> */
    private function queueWindow(Audit $audit): array
    {
        $deadline = min(now()->addSeconds(config('pdf_reports.deadline_seconds')), $audit->expires_at);
        return ['status' => 'queued', 'deadline_at' => $deadline, 'queue_token' => (string) Str::uuid(),
            'dispatches' => 0, 'dispatched_at' => null, 'fence' => null, 'artifacts_cleaned_at' => null,
            'started_at' => null, 'finished_at' => null, 'error_code' => null];
    }

    private function schedule(PdfReport $task): void
    {
        $task->update(['dispatches' => $task->dispatches + 1, 'dispatched_at' => now()]);
        $id = $task->id;
        $token = $task->queue_token;
        DB::afterCommit(static function () use ($id, $token): void {
            try {
                PdfReportJob::dispatch($id, $token);
            } catch (\Exception) {
                // SQL stav umožní opakované doručení i po výpadku fronty.
            }
        });
    }

    public function claim(string $id, ?string $queueToken = null): ?PdfReport
    {
        if (!config('pdf_reports.enabled')) {
            return null;
        }
        $task = PdfReport::find($id);
        if ($task === null) {
            return null;
        }
        return DB::transaction(function () use ($task, $queueToken): ?PdfReport {
            $audit = Audit::whereKey($task->audit_id)->lockForUpdate()->first();
            $current = PdfReport::whereKey($task->id)->lockForUpdate()->first();
            if ($audit === null || $current === null || $current->status !== 'queued' || $current->queue_token !== $queueToken
                || !$this->hasTimeToClaim($current->deadline_at)) {
                return null;
            }
            if (!$this->validSelection($audit, $current)) {
                $this->markFailed($current, 'pdf_task_stale');
                return null;
            }
            $current->update(['status' => 'running', 'fence' => (string) Str::uuid(), 'started_at' => now()]);
            return $current;
        });
    }

    public function guard(PdfReport $task): void
    {
        $current = PdfReport::find($task->id);
        $audit = Audit::find($task->audit_id);
        if ($current === null || $audit === null || $current->status !== 'running'
            || !hash_equals((string) $task->fence, (string) $current->fence) || $current->deadline_at->isPast()
            || $current->started_at === null || $current->started_at->addSeconds(50)->isPast()
            || !$this->validSelection($audit, $current)) {
            throw new CrawlFailure('pdf_task_stale');
        }
    }

    public function run(PdfReport $task): void
    {
        $key = $this->key($task);
        try {
            $this->guard($task);
            $audit = Audit::findOrFail($task->audit_id);
            $html = app(PdfDocument::class)->html($audit, $task->packages, $task->variant);
            $pdf = app(PdfRenderer::class)->render($html, $task->id, $task->fence, fn () => $this->guard($task));
            DB::transaction(function () use ($task, $key, $pdf): void {
                $audit = Audit::whereKey($task->audit_id)->lockForUpdate()->firstOrFail();
                PdfReport::whereKey($task->id)->lockForUpdate()->firstOrFail();
                $this->guard($task);
                if (!Storage::disk('local')->put($key, $pdf['bytes'], ['visibility' => 'private'])) {
                    throw new CrawlFailure('pdf_storage_failed');
                }
                $this->guard($task);
                $asset = (string) Str::uuid();
                DB::table('audit_assets')->insert(['id' => $asset, 'audit_id' => $audit->id, 'type' => 'pdf', 'private_key' => $key,
                    'mime' => 'application/pdf', 'size' => strlen($pdf['bytes']), 'expires_at' => $audit->expires_at, 'created_at' => now(), 'updated_at' => now()]);
                PdfReport::whereKey($task->id)->update(['status' => 'completed', 'asset_id' => $asset, 'finished_at' => now(),
                    'methodology' => json_encode(['version' => config('pdf_reports.version'), 'tool' => 'Chromium', 'tool_version' => $pdf['tool_version'],
                        'network_enabled' => false, 'javascript_enabled' => false, 'format' => 'A4', 'measured_at' => now()->toIso8601String()], JSON_THROW_ON_ERROR)]);
            });
        } catch (\Throwable) {
            // Provozní evidence nikdy neobsahuje HTML, URL, odpověď rendereru ani osobní údaje.
            $this->fail($task->id, 'pdf_generation_failed', $task->fence);
        } finally {
            $this->cleanFailedAttempt($task);
        }
    }

    public function fail(string $id, string $code, string $fence): void
    {
        PdfReport::whereKey($id)->where('status', 'running')->where('fence', $fence)
            ->update(['status' => 'failed', 'error_code' => $code, 'finished_at' => now()]);
    }

    public function recover(): void
    {
        foreach (PdfReport::whereIn('status', PdfReport::ACTIVE)->lazyById(100) as $task) {
            $this->recoverActive($task);
        }
        foreach (PdfReport::where('status', 'failed')->whereNotNull('fence')->whereNull('artifacts_cleaned_at')->lazyById(100) as $task) {
            $this->cleanFailedAttempt($task);
        }
    }

    private function recoverActive(PdfReport $task): void
    {
        DB::transaction(function () use ($task): void {
            $audit = Audit::whereKey($task->audit_id)->lockForUpdate()->first();
            $current = PdfReport::whereKey($task->id)->lockForUpdate()->first();
            if ($audit === null || $current === null || !in_array($current->status, PdfReport::ACTIVE, true)) {
                return;
            }
            if ($current->status === 'running') {
                if (!$this->eligible($audit) || !$current->deadline_at->isFuture()
                    || $current->started_at === null || $current->started_at->addSeconds(60)->isPast()) {
                    $this->markFailed($current, 'pdf_expired_or_interrupted');
                }
                return;
            }

            if (!$this->validSelection($audit, $current)) {
                $this->markFailed($current, 'pdf_task_stale');
            } elseif (!$this->hasTimeToClaim($current->deadline_at)) {
                $window = $this->queueWindow($audit);
                if (!config('pdf_reports.enabled') || $current->queue_recovered || !$this->hasTimeToClaim($window['deadline_at'])) {
                    $this->markFailed($current, 'pdf_expired_or_interrupted');
                    return;
                }
                $current->update($window + ['queue_recovered' => true]);
                $this->schedule($current);
            } elseif (config('pdf_reports.enabled') && $current->dispatches < 3
                && ($current->dispatched_at === null || $current->dispatched_at->lessThanOrEqualTo(now()->subSeconds(30)))) {
                if ($current->queue_token === null) {
                    $current->update(['queue_token' => (string) Str::uuid()]);
                }
                $this->schedule($current);
            }
        });
    }

    private function markFailed(PdfReport $task, string $code): void
    {
        $task->update(['status' => 'failed', 'error_code' => $code, 'finished_at' => now()]);
    }

    private function cleanFailedAttempt(PdfReport $task): void
    {
        DB::transaction(function () use ($task): void {
            $current = PdfReport::whereKey($task->id)->where('status', 'failed')
                ->where('fence', $task->fence)->whereNotNull('fence')->whereNull('artifacts_cleaned_at')->lockForUpdate()->first();
            if ($current !== null) {
                $this->cleanupFailed($current);
            }
        });
    }

    private function cleanupFailed(PdfReport $task): bool
    {
        if ($task->fence === null || $task->artifacts_cleaned_at !== null) {
            return true;
        }
        if (!$this->artifacts->delete($task->audit_id, $this->key($task))) {
            return false;
        }
        $task->update(['artifacts_cleaned_at' => now()]);
        return true;
    }

    private function hasTimeToClaim(\DateTimeInterface $deadline): bool
    {
        return $deadline >= now()->addSeconds(40);
    }

    private function validSelection(Audit $audit, PdfReport $task): bool
    {
        return $this->eligible($audit) && in_array($task->variant, ['client', 'technical'], true)
            && $task->packages !== [] && count(array_unique($task->packages)) === count($task->packages)
            && array_diff($task->packages, $audit->categories) === []
            && hash_equals($this->selectionHash($audit, $task->packages, $task->variant), $task->selection_hash);
    }

    public function key(PdfReport $task): string
    {
        return 'audits/'.$task->audit_id.'/pdf-'.$task->id.'-'.$task->fence.'.pdf';
    }

    /** @param list<string> $packages */
    public function selectionHash(Audit $audit, array $packages, string $variant = 'client'): string
    {
        sort($packages);
        $manual = \App\Modules\Manual\ManualRequest::where('audit_id', $audit->id)->first();
        $review = \App\Modules\Reports\ReportReview::where('audit_id', $audit->id)->first();
        $selection = [$packages, config('pdf_reports.version'), $variant, app(\App\Modules\Reports\ReportReviews::class)->digest($audit, $review), $review?->approved_hash];
        if ($manual !== null) {
            $selection[] = [$manual->client_summary, $manual->limitations_note, $manual->review_hash, $manual->reviewed_at];
        }
        return hash('sha256', json_encode($selection, JSON_THROW_ON_ERROR));
    }

    private function eligible(Audit $audit): bool
    {
        return in_array($audit->status, ['completed', 'partial'], true) && $audit->expires_at->isFuture()
            && app(\App\Modules\Manual\ManualRegistry::class)->allowsAudit($audit);
    }
}
