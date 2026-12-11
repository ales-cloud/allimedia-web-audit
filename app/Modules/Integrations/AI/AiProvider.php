<?php

declare(strict_types=1);

namespace App\Modules\Integrations\AI;

interface AiProvider
{
    public function generate(string $instructions, string $untrustedData, string $model, int $maxOutputTokens, string $idempotencyKey): AiResponse;
}
