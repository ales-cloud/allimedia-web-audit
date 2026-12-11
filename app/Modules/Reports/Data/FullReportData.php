<?php

declare(strict_types=1);

namespace App\Modules\Reports\Data;

use Illuminate\Support\Collection;

final readonly class FullReportData
{
    /** @param Collection<int, \stdClass> $checks
     * @param Collection<int, \stdClass> $pages
     * @param array<string, string> $names
     * @param list<array<string, mixed>> $technologies
     * @param array<string, array<string, mixed>> $scores
     * @param list<array<string, mixed>> $repairPlan
     * @param array<string, mixed> $entityGraph
     */
    public function __construct(public ReportSummary $summary, public Collection $checks, public Collection $pages, public array $names, public array $technologies, public array $scores = [], public array $repairPlan = [], public array $entityGraph = [])
    {
    }
}
