<?php

declare(strict_types=1);

namespace App\Modules\Integrations\AI;

final class TokenEstimator
{
    public function upperBound(string $instructions, string $data): int
    {
        // Konzervativní bajtová horní mez + obálka; nejde o přesný tokenizer modelu.
        return strlen($instructions) + strlen($data) + 1024;
    }
}
