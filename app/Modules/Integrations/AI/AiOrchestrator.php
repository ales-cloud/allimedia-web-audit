<?php

declare(strict_types=1);

namespace App\Modules\Integrations\AI;

use App\Modules\Audit\Audit;

final class AiOrchestrator
{
    public function __construct(private BudgetLedger $ledger, private PriceCatalog $prices, private TokenEstimator $tokens)
    {
    }

    public function run(Audit $audit, string $instructions, string $untrustedData, string $templateVersion, string $model, string $mode, int $maxOutput, string $requestId, AiProvider $provider): ?AiResponse
    {
        // V této fázi je průchod možný pouze v testech, nikdy přes produkční adapter.
        if (!app()->environment('testing') || !config('ai.test_adapter_enabled') || !$provider instanceof FakeAiProvider) {
            throw new AiFailure('paid_calls_disabled');
        }
        if (!in_array($mode, config('ai.allowed_modes'), true)) {
            throw new AiFailure('mode_disabled');
        }
        $price = $this->prices->model($model);
        $inputBound = $this->tokens->upperBound($instructions, $untrustedData);
        $fingerprint = hash_hmac('sha256', $instructions."\0".$untrustedData, config('app.key'));
        $row = $this->ledger->reserve($audit, $mode, $model, $templateVersion, $price, $inputBound, $maxOutput, $requestId, $fingerprint);
        if ($row->status !== 'reserved' || !$this->ledger->dispatch($row->id)) {
            return null;
        }
        try {
            $response = $provider->generate($instructions, $untrustedData, $model, $maxOutput, $requestId);
            $this->ledger->settle($row->id, $this->prices->cost($price, $response->inputTokens, $response->outputTokens), $response->inputTokens, $response->outputTokens);
            if (strlen($response->text) > 4000000 || !mb_check_encoding($response->text, 'UTF-8') || $response->inputTokens > $inputBound || $response->outputTokens > $maxOutput) {
                throw new AiFailure('invalid_response');
            }
            return $response;
        } catch (\Throwable) {
            // Timeout i neznámá chyba drží rezervaci. Žádný automatický retry.
            $this->ledger->fail($row->id, false);
            return null;
        }
    }
}
