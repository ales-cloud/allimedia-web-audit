<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Modules\Audit\FixtureAudit;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class FixtureAuditStep implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 20;

    public function __construct(public string $auditId)
    {
        $this->onQueue('default');
    }

    public function handle(FixtureAudit $fixtures): void
    {
        if ($fixtures->step($this->auditId)) {
            self::dispatch($this->auditId)->delay(2);
        }
    }

    public function failed(?\Throwable $exception): void
    {
        // Veřejný stav používá stabilní kód, nikoli text interní výjimky.
        app(FixtureAudit::class)->fail($this->auditId);
    }
}
