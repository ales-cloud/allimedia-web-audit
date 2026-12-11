<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Modules\Browser\BrowserTask;
use App\Modules\Browser\BrowserTaskProcessor;
use App\Modules\Browser\BrowserTasks;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class BrowserTaskJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 40;
    public int $timeout = 45;
    public bool $failOnTimeout = true;
    private ?string $fence = null;

    public function __construct(public string $taskId, int $priority = 0)
    {
        $this->onQueue($priority === 1 ? 'browser-priority' : 'browser');
    }

    public function handle(BrowserTasks $tasks, BrowserTaskProcessor $processor): void
    {
        $task = $tasks->claim($this->taskId);
        if ($task !== null) {
            $this->fence = $task->fence;
            $processor->run($task);
        } elseif (BrowserTask::find($this->taskId)?->status === 'queued') {
            $tasks->recover();
            $this->release(3);
        }
    }

    public function failed(?\Throwable $exception): void
    {
        if ($this->fence !== null || BrowserTask::find($this->taskId)?->status === 'queued') {
            app(BrowserTasks::class)->terminal($this->taskId, 'failed', 'browser_worker_interrupted', $this->fence);
        }
    }
}
