<?php

declare(strict_types=1);

namespace App\Modules\Integrations\AI;

final class PriceCatalog
{
    /** @return array{version: string, input: int, output: int} */
    public function model(string $model): array
    {
        $prices = config('ai.prices');
        $rate = $prices['models'][$model] ?? null;
        if (!in_array($model, config('ai.allowed_models'), true) || !is_array($rate) || !is_string($prices['valid_from']) || !is_string($prices['valid_until'])
            || now('UTC')->format('Y-m-d') < $prices['valid_from'] || now('UTC')->format('Y-m-d') > $prices['valid_until']) {
            throw new AiFailure('price_unavailable');
        }
        foreach (['input', 'output'] as $key) {
            if (!is_int($rate[$key] ?? null) || $rate[$key] < 0 || $rate[$key] > 1000000000) {
                throw new AiFailure('invalid_price');
            }
        }
        return ['version' => $prices['version'], 'input' => $rate['input'], 'output' => $rate['output']];
    }

    /** @param array<string, mixed> $price */
    public function cost(array $price, int $input, int $output): int
    {
        foreach (['input', 'output'] as $key) {
            if (!is_int($price[$key] ?? null) || $price[$key] < 0 || $price[$key] > 1000000000) {
                throw new AiFailure('invalid_price');
            }
        }
        if ($input < 0 || $output < 0 || $input > 1000000 || $output > 1000000) {
            throw new AiFailure('token_limit');
        }
        // Sazby: mikroUSD za milion tokenů. Zaokrouhlení vždy nahoru, bez float.
        return intdiv($price['input'] * $input + 999999, 1000000) + intdiv($price['output'] * $output + 999999, 1000000);
    }
}
