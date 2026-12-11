<?php

declare(strict_types=1);

namespace App\Modules\Reports;

use App\Modules\Audit\AuditRelationships;
use Illuminate\Support\Collection;

final class StoredEvidence
{
    /** @param Collection<int, \stdClass> $checks
     * @param Collection<int, \stdClass> $pages
     * @return array<string, array<string, int|string>>
     */
    public function forChecks(Collection $checks, Collection $pages): array
    {
        $index = $facts = [];
        foreach ($pages as $page) {
            $facts[$page->id] = AuditRelationships::facts($page->analysis);
            $index[$page->url_hash] = $page;
        }
        foreach ($pages as $page) {
            if ($page->final_url_hash !== null) {
                $index[$page->final_url_hash] ??= $page;
            }
        }
        $evidence = [];
        foreach ($checks as $check) {
            $source = $facts[$check->audit_page_id] ?? [];
            if (in_array($check->rule_key, ['technical.http_status', 'technical.redirect', 'technical.redirect_chain'], true) && is_string($source['final_url'] ?? null)) {
                $evidence[$check->id]['observed_final_address'] = app(SafeReportUrl::class)->format($source['final_url']);
            }
            if (!in_array($check->rule_key, ['links.redirected', 'links.chains', 'links.target_status', 'links.known_broken'], true)) {
                continue;
            }
            $number = 0;
            foreach ($source['link_targets'] ?? [] as $url) {
                if (!is_string($url) || $number >= 5) {
                    continue;
                }
                $hash = hash('sha256', $url);
                $target = $index[$hash] ?? null;
                if ($target === null || $target->http_status === null) {
                    continue;
                }
                $redirects = $target->url_hash === $hash ? ($facts[$target->id]['redirect_count'] ?? 0) : 0;
                $matches = match ($check->rule_key) {
                    'links.redirected' => $redirects > 0,
                    'links.chains' => $redirects > 1,
                    default => $target->http_status >= 400,
                };
                if (!$matches) {
                    continue;
                }
                $prefix = 'observed_target_'.(++$number);
                $evidence[$check->id][$prefix] = app(SafeReportUrl::class)->format($url);
                $evidence[$check->id][$prefix.'_http_status'] = (int) $target->http_status;
                $evidence[$check->id][$prefix.'_redirects'] = (int) $redirects;
            }
        }
        return $evidence;
    }
}
