<?php

declare(strict_types=1);

namespace App\Modules\Browser;

use App\Modules\Audit\Audit;
use App\Modules\Audit\AuditRelationships;
use App\Modules\Audit\AuditResultStore;
use App\Modules\Audit\Data\PageSnapshot;
use App\Modules\Checks\Shared\HtmlFacts;
use App\Modules\Checks\Technical\BrowserChecks;
use App\Modules\Crawling\CrawlFailure;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class BrowserTaskProcessor
{
    public function run(BrowserTask $task): void
    {
        $tasks = app(BrowserTasks::class);
        try {
            $tasks->guard($task->id, $task->fence);
            $audit = Audit::findOrFail($task->audit_id);
            $observation = app(BrowserSnapshotClient::class)->renderTask($audit, $task);
            $this->complete($task, $observation);
        } catch (\Throwable $exception) {
            $code = $exception instanceof CrawlFailure && in_array($exception->reason, ['browser_timeout', 'browser_busy', 'browser_unavailable', 'browser_disabled', 'browser_storage_failed', 'sandbox_unavailable', 'browser_task_stale', 'browser_invalid_response', 'browser_input_failed', 'browser_navigation_failed', 'browser_measurement_failed', 'browser_accessibility_failed', 'browser_screenshot_failed'], true)
                ? $exception->reason : 'browser_failed';
            $tasks->terminal($task->id, 'failed', $code, $task->fence);
        } finally {
            // Potvrzené ukončení rendereru je podmínkou bezpečného předání slotu.
            if ((app(BrowserControl::class)->request('cancel', $task->id, $task->fence)['ok'] ?? false) === true) {
                $tasks->release($task);
            }
            $tasks->finalize($task->audit_id);
        }
    }

    public function complete(BrowserTask $task, BrowserObservation $observation): void
    {
        $tasks = app(BrowserTasks::class);
        $tasks->guard($task->id, $task->fence, 'saving');
        $audit = Audit::findOrFail($task->audit_id);
        app(BrowserResultStore::class)->save(
            $audit,
            $task->audit_page_id,
            $observation,
            fn () => $tasks->guard($task->id, $task->fence, 'saving'),
            function () use ($tasks, $task, $audit, $observation): void {
                $current = $tasks->guard($task->id, $task->fence, 'saving');
                $page = DB::table('audit_pages')->where('audit_id', $audit->id)->where('id', $task->audit_page_id)->first();
                if ($page === null || $page->analysis === null) {
                    throw new CrawlFailure('browser_task_stale');
                }
                $facts = AuditRelationships::facts($page->analysis);
                $facts['browser'] = $observation->facts();
                DB::table('audit_pages')->where('id', $page->id)->update(['analysis' => Crypt::encryptString(json_encode($facts, JSON_THROW_ON_ERROR)), 'updated_at' => now()]);
                $snapshot = new PageSnapshot($facts['final_url'] ?? Crypt::decryptString($page->url), $page->http_status ?? 0, [], '', facts: $facts);
                foreach ((new BrowserChecks())->all(new HtmlFacts()) as $rule) {
                    app(AuditResultStore::class)->check($audit, $page->id, $rule->evaluate($snapshot));
                }
                $current->update(['status' => 'completed', 'input' => null, 'finished_at' => now(), 'duration_ms' => min(1000000, (int) $current->started_at->diffInMilliseconds(now())), 'resources' => $observation->resources]);
            },
            $tasks->artifactPrefix($task)
        );
    }
}
