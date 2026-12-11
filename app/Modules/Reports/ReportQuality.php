<?php

declare(strict_types=1);

namespace App\Modules\Reports;

use App\Modules\Audit\Audit;
use App\Modules\Audit\PackageCatalog;
use App\Modules\Browser\BrowserReport;
use App\Modules\Reports\Data\FullReportData;

final class ReportQuality
{
    /** @return array<string, mixed> */
    public function build(Audit $audit, FullReportData $report): array
    {
        $unverified = [];
        $groups = [];
        $review = ReportReview::where('audit_id', $audit->id)->first();
        foreach ($report->checks as $row) {
            $dto = $row->presentation;
            if (in_array($row->status, ['unavailable', 'error'], true)) {
                $raw = json_decode($row->evidence, true, 32, JSON_THROW_ON_ERROR);
                $reason = $this->reason($row->rule_key, $row->status, $raw);
                $unverified[$reason] = ($unverified[$reason] ?? 0) + 1;
            }
            if (!in_array($row->status, ['fail', 'warning'], true)) {
                continue;
            }
            if (($review?->decisions[$row->id]['state'] ?? '') === 'exclude') {
                continue;
            }
            if ($row->rule_key === 'seo.h1_count' && ($dto->evidence['count'] ?? null) === 0
                && isset($groups['seo.h1']['pages'][$row->audit_page_id])) {
                $groups['seo.h1']['related_rules']['seo.h1_count'] = true;
                continue;
            }
            $manual = ($review?->decisions[$row->id]['state'] ?? '') === 'manual' || $dto->heuristic || $dto->confidence === null || $dto->confidence < 0.9 || $dto->evidence === []
                || in_array($row->rule_key, ['seo.h1_count', 'seo.heading_hierarchy', 'seo.title_length', 'seo.description_length', 'links.duplicates', 'links.empty', 'links.redirected', 'images.dimensions'], true);
            $rank = $manual ? 4 : (['critical' => 0, 'high' => 1, 'medium' => 2, 'low' => 3][$row->severity] ?? 4);
            $groups[$row->rule_key] ??= ['rule' => $row->rule_key, 'name' => $dto->name, 'rank' => $rank, 'manual' => $manual, 'instances' => [], 'pages' => [], 'related_rules' => []];
            $groups[$row->rule_key]['rank'] = min($groups[$row->rule_key]['rank'], $rank);
            $groups[$row->rule_key]['instances'][] = $dto;
            $groups[$row->rule_key]['pages'][$row->audit_page_id ?? 'global'] = $dto->url ?? 'Celý vzorek';
        }
        uasort($groups, static fn (array $a, array $b): int => ($a['rank'] <=> $b['rank']) ?: strcmp($a['rule'], $b['rule']));
        $areas = [];
        foreach ($audit->categories as $category) {
            $checks = $report->checks->whereIn('rule_key', app(PackageCatalog::class)->ids([$category]));
            $score = $report->scores[$category] ?? [];
            $areas[$category] = ['score' => $score, 'results' => $checks->count(), 'rules' => $checks->unique('rule_key')->count(),
                'states' => $checks->countBy('status')->all(),
                'evaluated_results' => $checks->whereIn('status', ['pass', 'fail', 'warning', 'info'])->count(),
                'outside_score' => $checks->filter(static fn ($r): bool => in_array($r->status, ['fail', 'warning'], true) && in_array($r->severity, ['critical', 'high'], true)
                    && !in_array($r->id, array_merge(...array_column($score['rules'] ?? [], 'checks')), true))->count(),
                'interpretation' => ($score['value'] ?? null) === null ? 'Skóre nebylo vydáno: není doložen dostatek způsobilých podkladů.'
                    : ((float) $score['value'] === 100.0 ? 'V bodovaných kontrolách nebyl zjištěn nedostatek. Výsledek nepokrývá všechny aspekty oblasti.'
                        : 'Skóre shrnuje pouze způsobilé bodované kontroly. Nedostatky a omezení mimo metodiku jsou uvedeny samostatně.')];
        }
        $successes = $report->checks->filter(static fn ($r): bool => $r->status === 'pass' && ($review?->decisions[$r->id]['state'] ?? '') !== 'exclude' && $r->presentation->evidence !== []
            && !$report->checks->contains(static fn ($other): bool => $other->rule_key === $r->rule_key && in_array($other->status, ['fail', 'warning'], true)))
            ->unique('rule_key')->sortBy(static fn ($r): int => array_search($r->rule_key, ['technical.http_status', 'technical.https', 'technical.html_lang', 'seo.title', 'technical.charset', 'technical.viewport', 'technical.canonical'], true) === false ? 100 : (int) array_search($r->rule_key, ['technical.http_status', 'technical.https', 'technical.html_lang', 'seo.title', 'technical.charset', 'technical.viewport', 'technical.canonical'], true))->values();
        return ['groups' => array_values($groups), 'unverified' => $unverified, 'areas' => $areas, 'successes' => $successes,
            'counts' => $report->checks->countBy('status')->all(), 'missing_evidence' => $report->checks->filter(static fn ($r): bool => $r->presentation->evidence === [])->count(),
            'insufficient_for_verdict' => $report->checks->filter(static fn ($r): bool => in_array($r->status, ['unavailable', 'error'], true)
                || array_diff_key($r->presentation->evidence, array_flip(['reason', 'heuristic', 'sample_limit', 'source'])) === [])->count(),
            'browser' => app(BrowserReport::class)->state($audit),
            'summary' => 'Analyzovaný vzorek obsahuje '.$report->summary->pages_processed.' zpracovaných URL a '.$report->checks->count().' výsledků. '
                .count($groups).' skupin upozornění vyžaduje posouzení podle uvedené jistoty; '
                .$report->checks->whereIn('status', ['unavailable', 'error'])->count().' výsledků nebylo možné ověřit. Nelze z toho odvodit bezchybnost celého webu.'];
    }

    /** @param array<string, mixed> $evidence */
    public function reason(string $rule, string $status, array $evidence): string
    {
        $reason = is_string($evidence['reason'] ?? null) ? $evidence['reason'] : '';
        return match (true) {
            $status === 'error' => 'Chyba vykonání kontroly',
            str_starts_with($rule, 'browser.'), str_contains($reason, 'browser') => 'Chybějící browserové měření',
            str_contains($reason, 'limit'), str_contains($reason, 'quota'), str_contains($reason, 'timeout') => 'Překročený limit nebo čas',
            str_contains($reason, 'unsupported'), str_contains($reason, 'format') => 'Nepodporovaný formát',
            str_contains($reason, 'sample'), str_contains($reason, 'pages') => 'Nedostatečný vzorek',
            str_contains($reason, 'network'), str_contains($reason, 'fetch'), str_contains($reason, 'dns') => 'Chybějící síťová evidence',
            $reason !== '' => 'Jiný uložený důvod: '.ReportVocabulary::reason($reason),
            default => 'Chybějící uložená data nebo neuvedený důvod',
        };
    }
}
