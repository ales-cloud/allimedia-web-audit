<?php

declare(strict_types=1);

namespace App\Modules\Reports\Data;

use App\Modules\Audit\Audit;
use Carbon\CarbonImmutable;

final readonly class ReportSummary
{
    /** @param list<string> $categories
     * @param array<string, mixed> $scope
     */
    public function __construct(
        public string $host,
        public string $status,
        public string $mode,
        public array $categories,
        public array $scope,
        public string $rules_version,
        public CarbonImmutable $created_at,
        public ?CarbonImmutable $completed_at,
        public CarbonImmutable $expires_at,
        public int $pages_processed,
        public int $pages_discovered,
        public ?string $error_code,
    ) {
    }

    public static function from(Audit $audit): self
    {
        return new self(
            $audit->host,
            $audit->status,
            $audit->mode,
            $audit->categories,
            array_intersect_key($audit->scope, array_flip(['max_pages', 'max_depth'])),
            $audit->rules_version,
            CarbonImmutable::parse($audit->created_at),
            $audit->completed_at,
            $audit->expires_at,
            $audit->pages_processed,
            $audit->pages_discovered,
            $audit->error_code
        );
    }
}
