<?php

declare(strict_types=1);

namespace App\Modules\Reports\Data;

final readonly class PreviewReportData
{
    /** @param array<string, int> $counts
     * @param list<array{name: string, status: string, explanation: string, recommendation: ?string}> $findings
     */
    public function __construct(public ReportSummary $summary, public array $counts, public array $findings)
    {
    }
}
