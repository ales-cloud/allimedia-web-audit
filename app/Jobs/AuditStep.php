<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Modules\Audit\AuditRunner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class AuditStep implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;
    public int $timeout = 75;

    public function __construct(public string $auditId)
    {
        $this->onQueue('audits');
    }

    public function handle(AuditRunner $runner): void
    {
        if ($runner->step($this->auditId)) {
            self::dispatch($this->auditId)->delay(2);
        }
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [5, 15, 30];
    }
}
