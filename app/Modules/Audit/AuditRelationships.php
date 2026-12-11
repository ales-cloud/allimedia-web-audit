<?php

declare(strict_types=1);

namespace App\Modules\Audit;

use App\Modules\Audit\Data\PageSnapshot;
use App\Modules\Checks\Shared\RuleCatalog;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class AuditRelationships
{
    public function __construct(private AuditResultStore $results, private RuleCatalog $catalog)
    {
    }

    /** @return array<string, mixed> */
    public static function facts(?string $encrypted): array
    {
        return $encrypted === null ? [] : json_decode(Crypt::decryptString($encrypted), true, 32, JSON_THROW_ON_ERROR);
    }

    public function evaluate(Audit $audit): void
    {
        $pages = DB::table('audit_pages')->where('audit_id', $audit->id)->get()->all();
        $discovered = DB::table('audit_discovered_urls')->where('audit_id', $audit->id)->get();
        $discovery = $discovered->where('kind', 'html')->keyBy('url_hash');
        $images = $discovered->where('kind', 'image')->keyBy('url_hash');
        $index = [];
        foreach ($pages as $page) {
            $page->facts = self::facts($page->analysis);
            $page->alternates = $page->facts['alternates'] ?? [];
            $row = $discovery->get($page->url_hash);
            if ($row?->alternates !== null) {
                $page->alternates = [...$page->alternates, ...self::facts($row->alternates)];
            }
            $index[$page->url_hash] = $page;
        }
        // Přímá odpověď má přednost před aliasem; cache nikdy nesdílí jiný audit.
        foreach ($pages as $page) {
            if ($page->final_url_hash !== null && !isset($index[$page->final_url_hash])) {
                $index[$page->final_url_hash] = $page;
            }
        }
        $root = hash('sha256', $audit->normalized_url);
        $depths = [$root => 0];
        for ($level = 0; $level < 25; $level++) {
            foreach ($depths as $hash => $depth) {
                if ($depth !== $level || !isset($index[$hash])) {
                    continue;
                }
                foreach ($index[$hash]->facts['link_targets'] ?? [] as $url) {
                    $target = hash('sha256', $url);
                    $depths[$target] ??= $level + 1;
                }
            }
        }
        $rules = $this->catalog->all();
        foreach ($pages as $page) {
            if ($page->analysis === null || $page->status === 'failed') {
                continue;
            }
            $f = $page->facts;
            $r = [];
            $links = ['known' => 0, 'unverified' => 0, 'bad' => 0, 'redirect' => 0, 'chain' => 0, 'canonical' => 0, 'noindex' => 0, 'html_known' => 0, 'redirect_known' => 0, 'http_2xx' => 0, 'http_3xx' => 0, 'http_4xx' => 0, 'http_5xx' => 0];
            foreach ($f['link_targets'] as $url) {
                $target = $index[hash('sha256', $url)] ?? null;
                if ($target === null || $target->http_status === null) {
                    $links['unverified']++;
                    continue;
                }
                $links['known']++;
                $statusGroup = 'http_'.intdiv($target->http_status, 100).'xx';
                if (isset($links[$statusGroup])) {
                    $links[$statusGroup]++;
                }
                $links['bad'] += $target->http_status >= 400 ? 1 : 0;
                if ($target->analysis === null) {
                    continue;
                }
                $links['redirect_known']++;
                $redirects = $target->url_hash === hash('sha256', $url) ? ($target->facts['redirect_count'] ?? 0) : 0;
                $links['redirect'] += $redirects > 0 ? 1 : 0;
                $links['chain'] += $redirects > 1 ? 1 : 0;
                if ($target->http_status < 400) {
                    $links['html_known']++;
                    $links['canonical'] += $target->facts['canonical_mismatch'] ?? false ? 1 : 0;
                    $links['noindex'] += $target->facts['effective_noindex'] ?? false ? 1 : 0;
                }
            }
            foreach (['target_status' => 'bad', 'redirected' => 'redirect', 'chains' => 'chain', 'noncanonical' => 'canonical', 'noindex' => 'noindex'] as $id => $metric) {
                $known = match ($id) {
                    'noncanonical', 'noindex' => $links['html_known'],
                    'redirected', 'chains' => $links['redirect_known'], default => $links['known'],
                };
                $r['links.'.$id] = $this->evidence($links[$metric], $known, $links['unverified'] + $links['known'] - $known);
                if ($id === 'target_status') {
                    foreach (['http_2xx', 'http_3xx', 'http_4xx', 'http_5xx'] as $code) {
                        $r['links.'.$id][$code] = $links[$code];
                    }
                }
            }
            $depth = $depths[$page->url_hash] ?? $depths[$page->final_url_hash] ?? null;
            $r['links.depth'] = ['result' => $depth === null ? 'unavailable' : 'info', 'depth' => $depth, 'sample_limit' => 200];
            $inSitemap = $discovery->get($page->url_hash)->in_sitemap ?? false;
            $r['links.potential_orphan'] = ['result' => !$inSitemap ? 'not_applicable' : ($depth === null ? 'warning' : 'info'), 'potential_orphan' => $inSitemap && $depth === null, 'heuristic' => true];
            $known = $unverified = $bad = $reciprocal = $canonical = $analyzed = 0;
            foreach (array_unique($page->alternates, SORT_REGULAR) as $alternate) {
                $target = $index[$alternate['target'] ?? ''] ?? null;
                if (!$alternate['valid_code'] || !$alternate['valid_url']) {
                    continue;
                }
                if ($alternate['url'] === null || $target === null || $target->http_status === null) {
                    $unverified++;
                    continue;
                }
                $known++;
                $bad += $target->http_status >= 400 ? 1 : 0;
                if ($target->analysis === null || $target->http_status >= 400) {
                    continue;
                }
                $analyzed++;
                $back = array_filter($target->alternates, static fn (array $a): bool => $a['valid_code'] && $a['valid_url'] && in_array($a['target'], [$page->url_hash, $page->final_url_hash], true));
                $reciprocal += $back === [] ? 1 : 0;
                $canonical += ($target->facts['canonical_mismatch'] ?? false) ? 1 : 0;
            }
            $r['hreflang.targets'] = $this->evidence($bad, $known, $unverified);
            $r['hreflang.reciprocal'] = $this->evidence($reciprocal, $analyzed, $unverified + $known - $analyzed);
            $r['hreflang.canonical'] = $this->evidence($canonical, $analyzed, $unverified + $known - $analyzed);
            $known = $bad = $unverified = 0;
            foreach ($f['image_targets'] as $url) {
                $image = $images->get(hash('sha256', $url));
                if ($image === null || $image->status !== 'completed' || $image->http_status === null || $image->http_status === 405) {
                    $unverified++;
                    continue;
                }
                $known++;
                $bad += $image->http_status >= 400 ? 1 : 0;
            }
            $r['images.broken'] = $this->evidence($bad, $known, $unverified);
            foreach (['title', 'description'] as $key) {
                $fingerprint = $f[$key.'_fingerprint'];
                $others = [];
                foreach ($pages as $other) {
                    if ($other->id !== $page->id && $other->final_url_hash !== $page->final_url_hash && $other->status === 'completed' && $other->http_status < 400 && $fingerprint !== null && ($other->facts[$key.'_fingerprint'] ?? null) === $fingerprint) {
                        $others[$other->final_url_hash] = true;
                    }
                }
                $r['metadata.'.$key.'_duplicates'] = ['result' => $fingerprint === null ? 'not_applicable' : (count($others) > 0 ? 'warning' : 'info'), 'count' => count($others), 'analyzed_pages' => count($pages)];
            }
            $redirectCount = $f['redirect_count'];
            $r['sitemap.status'] = ['result' => !$inSitemap ? 'not_applicable' : ($redirectCount > 0 || $page->http_status >= 400 ? 'warning' : 'pass'), 'http_status' => $redirectCount > 0 ? $f['initial_status'] : $page->http_status, 'final_http_status' => $page->http_status, 'redirect_count' => $redirectCount];
            $r['sitemap.noindex'] = ['result' => !$inSitemap ? 'not_applicable' : ($f['effective_noindex'] ? 'warning' : 'pass'), 'noindex' => $f['effective_noindex']];
            $snapshot = new PageSnapshot($f['final_url'], $page->http_status ?? 0, [], '', facts: $f, relations: $r);
            foreach ($rules as $rule) {
                if (isset($r[$rule->id()])) {
                    $result = $rule->evaluate($snapshot);
                    if (in_array($result->ruleId, (new PackageCatalog())->ids($audit->categories), true)) {
                        $this->results->check($audit, $page->id, $result);
                    }
                }
            }
        }
    }

    /** @return array<string, mixed> */
    private function evidence(int $bad, int $known, int $unknown): array
    {
        return ['result' => $bad > 0 ? 'warning' : ($known === 0 && $unknown > 0 ? 'unavailable' : 'info'), 'count' => $bad, 'known_targets' => $known, 'unverified_targets' => $unknown];
    }
}
