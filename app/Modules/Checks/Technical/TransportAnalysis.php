<?php

declare(strict_types=1);

namespace App\Modules\Checks\Technical;

use App\Modules\Audit\Data\PageSnapshot;

final class TransportAnalysis
{
    /** @return array<string, mixed> */
    public function extract(PageSnapshot $page): array
    {
        $h = $page->headers;
        $one = static fn (string $key): ?string => count($h[$key] ?? []) === 1 ? strtolower(trim($h[$key][0])) : null;
        $csp = $one('content-security-policy');
        $directives = [];
        foreach (explode(';', $csp ?? '') as $part) {
            $tokens = preg_split('/\s+/', trim($part), -1, PREG_SPLIT_NO_EMPTY);
            if ($tokens !== []) {
                $directives[$tokens[0]] ??= array_slice($tokens, 1);
            }
        }
        $hsts = $one('strict-transport-security');
        $age = preg_match('/(?:^|;)\s*max-age\s*=\s*"?(\d+)"?\s*(?:;|$)/', $hsts ?? '', $match) ? min(315360000, (int) $match[1]) : null;
        if (preg_match_all('/(?:^|;)\s*max-age\s*=/i', $hsts ?? '') !== 1) {
            $age = null;
        }
        $policy = $directives['script-src'] ?? $directives['default-src'] ?? null;
        $framing = $directives['frame-ancestors'] ?? null;
        $referrer = $one('referrer-policy');
        $referrerTokens = array_map('trim', explode(',', $referrer ?? ''));
        $known = ['no-referrer', 'same-origin', 'strict-origin', 'strict-origin-when-cross-origin', 'no-referrer-when-downgrade', 'origin', 'origin-when-cross-origin', 'unsafe-url'];
        $effective = null;
        foreach ($referrerTokens as $token) {
            if (in_array($token, $known, true)) {
                $effective = $token;
            }
        }
        $cache = $one('cache-control');
        $permissions = $one('permissions-policy');
        $type = $one('content-type');
        $redirects = $page->redirects;
        $observedHttp = count(array_filter($redirects, static fn ($hop): bool => str_starts_with($hop['url'] ?? '', 'http://'))) > 0;
        return ['observed' => $page->network !== null || $h !== [], 'network' => $page->network ?? [],
            'hsts_present' => isset($h['strict-transport-security']), 'hsts_age' => $age,
            'csp_present' => isset($h['content-security-policy']), 'csp_basic' => $policy !== null && $policy !== [] && !array_intersect($policy, ['*', "'unsafe-inline'", "'unsafe-eval'", 'http:']),
            'framing_present' => isset($h['x-frame-options']) || $framing !== null,
            'framing_basic' => ($framing !== null ? ($framing !== [] && !array_intersect($framing, ['*', 'http:', 'https:'])) : in_array($one('x-frame-options'), ['deny', 'sameorigin'], true)),
            'nosniff_present' => isset($h['x-content-type-options']), 'nosniff_valid' => $one('x-content-type-options') === 'nosniff',
            'referrer_present' => isset($h['referrer-policy']), 'referrer_valid' => $effective !== null && $effective !== 'unsafe-url',
            'permissions_present' => isset($h['permissions-policy']), 'permissions_basic' => $permissions !== null && (bool) preg_match('/(?:^|,)\s*[a-z][a-z0-9-]*\s*=\s*\([^()]*\)/', $permissions),
            'cache_present' => $cache !== null || isset($h['expires']), 'cache_private' => $cache !== null && (bool) preg_match('/(?:^|,)\s*(?:no-store|private)(?:\s*(?:,|$)|=)/', $cache),
            'cache_conflict' => $cache !== null && (bool) preg_match('/(?:^|,)\s*public\s*(?:,|$)/', $cache) && (bool) preg_match('/(?:^|,)\s*private\s*(?:,|$)/', $cache),
            'content_type_valid' => $type !== null && in_array(trim(explode(';', $type)[0]), ['text/html', 'application/xhtml+xml'], true),
            'compression_identity' => strtolower($one('content-encoding') ?? 'identity') === 'identity',
            'http_transition_observed' => $observedHttp, 'https_final' => str_starts_with($page->url, 'https://')];
    }
}
