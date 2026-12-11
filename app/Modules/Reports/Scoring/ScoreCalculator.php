<?php

declare(strict_types=1);

namespace App\Modules\Reports\Scoring;

final class ScoreCalculator
{
    public function __construct(private ScoringPolicy $policy)
    {
    }

    /** @param list<\stdClass> $rows
     * @param array<string, mixed> $methodology
     * @return array<string, mixed>
     */
    public function calculate(array $rows, string $package, int $pages, array $methodology): array
    {
        $families = $methodology['families'][$package];
        $weights = [];
        foreach ($families as $rules) {
            $weights += $rules;
        }
        $skipped = $units = $ruleDetails = [];
        foreach ($rows as $row) {
            $reason = isset($weights[$row->rule_key]) ? $this->policy->reason($row, $methodology) : 'not_weighted';
            if ($reason !== null) {
                $skipped[$row->rule_key][$reason] = true;
            }
            $page = $row->audit_page_id ?? 'global';
            $key = $row->rule_key.'|'.$page;
            $penalty = $reason === null ? intdiv(($methodology['status'][$row->status] ?? 0) * ($methodology['severity'][$row->severity] ?? 0)
                * (int) round((float) $row->confidence * 1000), 1000000) : null;
            $unit = ['rule' => $row->rule_key, 'page' => $page, 'reason' => $reason, 'penalty' => $penalty, 'check_id' => $row->id ?? null];
            $rank = [$penalty ?? -1, $reason ?? '', $row->id ?? ''];
            $previous = $units[$key] ?? null;
            if ($previous === null || $rank > [$previous['penalty'] ?? -1, $previous['reason'] ?? '', $previous['check_id'] ?? '']) {
                $units[$key] = $unit;
            }
        }
        ksort($units);
        foreach ($weights as $rule => $weight) {
            $observed = array_values(array_filter($units, static fn (array $unit): bool => $unit['rule'] === $rule));
            $eligible = array_values(array_filter($observed, static fn (array $unit): bool => $unit['reason'] === null));
            usort($eligible, static fn (array $a, array $b): int => ($b['penalty'] <=> $a['penalty']) ?: strcmp($a['page'], $b['page']));
            $irrelevant = count(array_filter($observed, static fn (array $unit): bool => in_array($unit['reason'], ['not_applicable', 'optional', 'purpose_unknown'], true)));
            $expected = max(0, (count(array_filter($observed, static fn (array $unit): bool => $unit['page'] === 'global')) > 0 ? 1 : max(1, $pages)) - $irrelevant);
            if ($observed === []) {
                $skipped[$rule]['not_computed'] = true;
            }
            $ruleDetails[$rule] = ['weight' => $weight, 'eligible' => count($eligible), 'expected' => $expected,
                'coverage' => $expected > 0 ? min(1000, intdiv(count($eligible) * 1000, $expected)) : 0,
                'penalty' => $eligible === [] ? 0 : intdiv(array_sum(array_column($eligible, 'penalty')), count($eligible)),
                'checks' => array_values(array_filter(array_column($eligible, 'check_id'))),
                'affected_pages' => count(array_filter($eligible, static fn (array $unit): bool => $unit['penalty'] > 0))];
        }
        $denominator = $loss = $possible = $covered = 0;
        $influences = [];
        foreach ($families as $family => $rules) {
            $available = array_intersect_key($ruleDetails, $rules);
            $expected = array_filter($available, static fn (array $rule): bool => $rule['expected'] > 0);
            $eligible = array_filter($available, static fn (array $rule): bool => $rule['eligible'] > 0);
            $possible += $expected === [] ? 0 : max(array_column($expected, 'weight'));
            if ($eligible === []) {
                continue;
            }
            $weight = max(array_column($eligible, 'weight'));
            $denominator += $weight;
            $covered += $weight * max(array_column($eligible, 'coverage'));
            $worst = 0;
            $ruleKey = null;
            foreach ($eligible as $key => $rule) {
                if ($rule['weight'] * $rule['penalty'] > $worst) {
                    $worst = $rule['weight'] * $rule['penalty'];
                    $ruleKey = $key;
                }
            }
            $loss += $worst;
            $influences[] = ['family' => $family, 'weight' => $weight, 'loss_units' => $worst, 'rule' => $ruleKey,
                'check_id' => $ruleKey === null ? null : ($eligible[$ruleKey]['checks'][0] ?? null),
                'affected_pages' => $ruleKey === null ? 0 : $eligible[$ruleKey]['affected_pages']];
        }
        $coverage = $possible > 0 ? min(1000, intdiv($covered, $possible)) : 0;
        $evaluated = count(array_filter($ruleDetails, static fn (array $rule): bool => $rule['eligible'] > 0));
        $sufficient = $denominator > 0 && $evaluated >= $methodology['minimum_rules'] && $coverage >= $methodology['minimum_coverage'];
        usort($influences, static fn (array $a, array $b): int => ($b['loss_units'] <=> $a['loss_units']) ?: strcmp($a['family'], $b['family']));
        ksort($skipped);
        foreach ($skipped as &$reasons) {
            ksort($reasons);
        }
        unset($reasons);
        return ['value' => $sufficient ? round(100 * (1 - $loss / ($denominator * 1000)), 2) : null,
            'version' => $methodology['version'], 'coverage' => (float) ($coverage / 10), 'evaluated_rules' => $evaluated,
            'skipped_rules' => count($skipped), 'skipped' => array_map(static fn (array $reasons): array => array_keys($reasons), $skipped),
            'rules' => $ruleDetails, 'influences' => $influences, 'sufficient' => $sufficient,
            'source_hash' => hash('sha256', json_encode([$units, $pages, $package, $methodology], JSON_THROW_ON_ERROR)),
            'pages' => $pages];
    }
}
