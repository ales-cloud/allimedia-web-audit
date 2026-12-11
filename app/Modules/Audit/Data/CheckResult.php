<?php

declare(strict_types=1);

namespace App\Modules\Audit\Data;

use App\Modules\Audit\Enums\AuditCategory;
use App\Modules\Audit\Enums\CheckStatus;
use App\Modules\Audit\Enums\Severity;
use InvalidArgumentException;

final readonly class CheckResult
{
    /** @param array<string, mixed> $evidence */
    public function __construct(
        public string $ruleId,
        public AuditCategory $category,
        public CheckStatus $status,
        public Severity $severity,
        public string $url,
        public ?float $confidence,
        public array $evidence,
        public string $explanation,
        public ?string $recommendation,
        public string $rulesVersion,
        public string $name = '',
    ) {
        if ($confidence !== null && (!is_finite($confidence) || $confidence < 0 || $confidence > 1)) {
            throw new InvalidArgumentException('Jistota musí být mezi 0 a 1 nebo nedostupná.');
        }
    }
}
