<?php

declare(strict_types=1);

namespace App\Modules\Integrations\AI;

final readonly class AiResponse
{
    public function __construct(public string $text, public int $inputTokens, public int $outputTokens)
    {
    }
}
