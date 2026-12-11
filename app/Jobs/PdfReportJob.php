<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Modules\Reports\Pdf\PdfTasks;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class PdfReportJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 45;
    public bool $failOnTimeout = true;
    public ?string $queueToken = null;

    public function __construct(public string $reportId, ?string $queueToken = null)
    {
        $this->queueToken = $queueToken;
        $this->onQueue('reports');
    }

    public function handle(PdfTasks $tasks): void
    {
        $task = $tasks->claim($this->reportId, $this->queueToken);
        if ($task !== null) {
            $tasks->run($task);
        }
    }

}
