<?php

declare(strict_types=1);

namespace App\Modules\Reports\Scoring;

use Illuminate\Support\Collection;

final class RepairPlan
{
    public const LABELS = ['Kritická', 'Vysoká', 'Střední', 'Nízká', 'Volitelné doporučení'];

    /** @param Collection<int, \stdClass> $checks
     * @param Collection<int, \stdClass> $pages
     * @return list<array<string, mixed>>
     */
    public function build(Collection $checks, Collection $pages): array
    {
        $groups = [];
        foreach ($checks as $check) {
            if (!in_array($check->status, ['fail', 'warning'], true)) {
                continue;
            }
            $dto = $check->presentation;
            $optional = $dto->heuristic || $dto->evidence === [] || $dto->confidence === null || $dto->confidence < 0.9
                || str_starts_with($check->rule_key, 'aeo.llms.') || str_starts_with($check->rule_key, 'aeo.faq.')
                || in_array($check->rule_key, ['seo.title_length', 'seo.description_length', 'seo.description', 'seo.h1_count', 'seo.heading_hierarchy', 'seo.noindex', 'seo.indexability', 'structured.properties', 'aeo.product.missing', 'security.hsts', 'security.cookies'], true);
            $rank = $optional ? 4 : (['critical' => 0, 'high' => 1, 'medium' => 2, 'low' => 3, 'informational' => 4][$check->severity] ?? 4);
            $family = $optional ? $check->rule_key : app(ScoringPolicy::class)->family($check->rule_key);
            $page = $pages->firstWhere('id', $check->audit_page_id);
            if (!isset($groups[$family]) || $rank < $groups[$family]['rank']) {
                $previous = $groups[$family]['pages'] ?? [];
                $groups[$family] = ['family' => $family, 'rank' => $rank, 'label' => self::LABELS[$rank], 'check_id' => $check->id,
                    'rule' => $check->rule_key, 'name' => $dto->name, 'why' => $dto->importance, 'recommendation' => $dto->recommendation,
                    'evidence' => $dto->evidence, 'pages' => $previous, 'confidence' => $dto->confidence,
                    'manual' => $optional, 'category' => $check->category];
            }
            if ($page !== null) {
                $groups[$family]['pages'][$page->id] = ['number' => $pages->search(fn ($item): bool => $item->id === $page->id) + 1, 'url' => $page->display_url];
            }
        }
        $result = array_values($groups);
        foreach ($result as &$item) {
            $item['pages'] = array_values($item['pages']);
            usort($item['pages'], static fn (array $a, array $b): int => $a['number'] <=> $b['number']);
            $item['affected_pages'] = count($item['pages']);
        }
        unset($item);
        usort($result, static fn (array $a, array $b): int => ($a['rank'] <=> $b['rank']) ?: ($b['affected_pages'] <=> $a['affected_pages']) ?: (($b['confidence'] ?? 0) <=> ($a['confidence'] ?? 0)) ?: strcmp($a['rule'], $b['rule']));
        return $result;
    }
}
