<?php

declare(strict_types=1);

namespace App\Modules\Integrations\AI;

final class FakeAiProvider implements AiProvider
{
    public int $calls = 0;

    public function __construct(private ?string $failure = null)
    {
        if (!app()->environment('testing') || !config('ai.test_adapter_enabled')) {
            throw new AiFailure('test_adapter_disabled');
        }
    }

    public function generate(string $instructions, string $untrustedData, string $model, int $maxOutputTokens, string $idempotencyKey): AiResponse
    {
        $this->calls++;
        if ($this->failure !== null) {
            throw new AiFailure($this->failure);
        }
        return new AiResponse('Při analýze jsem zjistil pouze lokální testovací podklady. Doporučuji ruční ověření.', 100, 20);
    }
}
