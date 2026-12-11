<?php

declare(strict_types=1);

namespace App\Modules\Reports\Scoring;

final class ScoringPolicy
{
    /** @param array<string, mixed> $methodology */
    public function reason(\stdClass $row, array $methodology): ?string
    {
        if (!in_array($row->status, ['pass', 'warning', 'fail', 'info', 'not_applicable', 'unavailable', 'error'], true)
            || !isset($methodology['severity'][$row->severity])) {
            return 'missing_evidence';
        }
        if (in_array($row->status, ['not_applicable', 'unavailable', 'error'], true)) {
            return $row->status;
        }
        $evidence = json_decode($row->evidence ?? '{}', true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($evidence) || $evidence === []) {
            return 'missing_evidence';
        }
        if (($evidence['heuristic'] ?? false) === true || str_starts_with($row->rule_key, 'aeo.content.') || str_starts_with($row->rule_key, 'aeo.faq.')) {
            return 'heuristic';
        }
        if (str_starts_with($row->rule_key, 'aeo.llms.') || ($evidence['optional'] ?? false) === true) {
            return 'optional';
        }
        if (($evidence['noindex'] ?? false) === true) {
            return 'purpose_unknown';
        }
        if ($row->confidence === null || (float) $row->confidence > 1 || (int) round((float) $row->confidence * 1000) < $methodology['minimum_confidence']) {
            return 'low_confidence';
        }
        if ($row->status === 'info') {
            $positive = $methodology['positive_info'][$row->rule_key] ?? null;
            if ($positive === null) {
                return 'optional';
            }
            foreach ($positive as $key => $value) {
                if (!array_key_exists($key, $evidence) || $evidence[$key] !== $value) {
                    return 'missing_evidence';
                }
            }
            if ($row->rule_key === 'seo.indexability' && (!is_int($evidence['http_status'] ?? null) || $evidence['http_status'] < 200 || $evidence['http_status'] >= 300)) {
                return 'missing_evidence';
            }
            if (in_array($row->rule_key, ['links.target_status', 'links.known_broken', 'links.chains', 'images.broken'], true) && ($evidence['known_targets'] ?? 0) < 1) {
                return 'missing_evidence';
            }
            if ($row->rule_key === 'metadata.title_duplicates' && ($evidence['analyzed_pages'] ?? 0) < 2) {
                return 'missing_evidence';
            }
        }
        return null;
    }

    public function family(string $rule): string
    {
        foreach (config('scoring.families') as $families) {
            foreach ($families as $family => $rules) {
                if (isset($rules[$rule])) {
                    return $family;
                }
            }
        }
        return $rule;
    }
}
