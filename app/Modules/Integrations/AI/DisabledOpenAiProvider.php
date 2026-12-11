<?php

declare(strict_types=1);

namespace App\Modules\Integrations\AI;

final class DisabledOpenAiProvider implements AiProvider
{
    public function generate(string $instructions, string $untrustedData, string $model, int $maxOutputTokens, string $idempotencyKey): AiResponse
    {
        throw new AiFailure('paid_calls_disabled');
    }
}
