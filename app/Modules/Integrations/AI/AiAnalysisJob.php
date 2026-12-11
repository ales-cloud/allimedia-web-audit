<?php

declare(strict_types=1);

namespace App\Modules\Integrations\AI;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;

/** Neaktivní hranice budoucí fronty: pouze UUID, žádné auditní texty ani klíče. */
final class AiAnalysisJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public readonly string $analysisId)
    {
        if (!Str::isUuid($analysisId)) {
            throw new AiFailure('invalid_request');
        }
        $this->onQueue('ai');
    }

    public function handle(): void
    {
        // Fáze 6 nikdy neodesílá požadavek poskytovateli, ani při ručním vložení jobu.
        throw new AiFailure('paid_calls_disabled');
    }
}
