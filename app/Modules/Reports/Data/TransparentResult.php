<?php

declare(strict_types=1);

namespace App\Modules\Reports\Data;

final readonly class TransparentResult
{
    /** @param array<string, int|float|bool|string> $evidence
     * @param list<array{id: string, name: string, description: string, url: ?string, instructions: string, limitations: string, prefill: bool}> $verification
     * @param list<string> $limitations
     */
    public function __construct(
        public string $ruleId,
        public string $rulesVersion,
        public string $presentationVersion,
        public string $name,
        public string $category,
        public string $status,
        public string $severity,
        public ?float $confidence,
        public string $result,
        public string $explanation,
        public string $importance,
        public string $recommendation,
        public string $action,
        public string $method,
        public bool $heuristic,
        public array $evidence,
        public ?string $evidenceUnavailable,
        public ?string $url,
        public ?string $performedAt,
        public array $verification,
        public string $manualVerification,
        public array $limitations,
    ) {
    }
}
