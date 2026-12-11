<?php

declare(strict_types=1);

namespace App\Modules\Crawling\Discovery;

use App\Modules\Crawling\Data\FetchResult;
use League\Uri\Uri;

final class RobotsPolicy
{
    /** @return array{state: string, rules: list<array{allow: bool, path: string}>, sitemaps: list<string>} */
    public function parse(FetchResult $result, string $agent): array
    {
        $empty = ['state' => 'unreachable', 'rules' => [], 'sitemaps' => []];
        if ($result->httpStatus !== null && $result->httpStatus >= 400 && $result->httpStatus < 500 && $result->httpStatus !== 429 && $result->errorCode !== 'quota_denied') {
            return [...$empty, 'state' => 'unavailable'];
        }
        if ($result->errorCode !== null || $result->httpStatus === null || $result->httpStatus >= 500) {
            return $empty;
        }
        if (strlen($result->html) > 512000 || !mb_check_encoding($result->html, 'UTF-8') || str_contains($result->html, "\0")) {
            return [...$empty, 'state' => 'invalid'];
        }
        $groups = [];
        $agents = [];
        $rules = [];
        $sitemaps = [];
        $recognized = 0;
        $hasContent = false;
        $hasRules = false;
        foreach (explode("\n", preg_replace('/^\xEF\xBB\xBF/', '', $result->html)) as $line) {
            $line = trim(explode('#', $line, 2)[0]);
            $hasContent = $hasContent || $line !== '';
            if (!str_contains($line, ':')) {
                continue;
            }
            [$key, $value] = array_map('trim', explode(':', $line, 2));
            $key = strtolower($key);
            if ($key === 'user-agent' && preg_match('/^(?:[a-zA-Z_-]+|\*)$/D', $value)) {
                if ($hasRules) {
                    $groups[] = ['agents' => $agents, 'rules' => $rules];
                    $agents = $rules = [];
                    $hasRules = false;
                }
                $agents[] = strtolower($value);
                $recognized++;
            } elseif (in_array($key, ['allow', 'disallow'], true) && $agents !== []) {
                $hasRules = true;
                $recognized++;
                if (str_starts_with($value, '/')) {
                    if (strlen($value) > 2048 || substr_count($value, '*') > 32 || count($rules) >= 4096) {
                        return [...$empty, 'state' => 'invalid'];
                    }
                    $rules[] = ['allow' => $key === 'allow', 'path' => $this->octets($value)];
                }
            } elseif ($key === 'sitemap' && count($sitemaps) < 4) {
                $sitemaps[] = $value;
                $recognized++;
            }
        }
        if ($agents !== []) {
            $groups[] = ['agents' => $agents, 'rules' => $rules];
        }
        if ($recognized === 0 && $hasContent) {
            return [...$empty, 'state' => 'invalid'];
        }
        $matches = [];
        $specific = false;
        foreach ($groups as $group) {
            if (in_array(strtolower($agent), $group['agents'], true)) {
                if (!$specific) {
                    $matches = [];
                    $specific = true;
                }
                $matches = [...$matches, ...$group['rules']];
            } elseif (!$specific && in_array('*', $group['agents'], true)) {
                $matches = [...$matches, ...$group['rules']];
            }
        }
        return ['state' => 'available', 'rules' => $matches, 'sitemaps' => $sitemaps];
    }

    /** @param array<string, mixed> $policy
     * @return array{allowed: bool, reason: string}
     */
    public function decide(array $policy, string $url): array
    {
        if (!isset($policy['state'], $policy['rules'])) {
            return ['allowed' => false, 'reason' => 'robots_unreachable'];
        }
        if (!in_array($policy['state'], ['available', 'unavailable'], true)) {
            return ['allowed' => false, 'reason' => 'robots_'.$policy['state']];
        }
        $path = $this->octets(Uri::new($url)->getPath());
        $best = -1;
        $allowed = true;
        foreach ($policy['rules'] as $rule) {
            $pattern = $rule['path'];
            $end = str_ends_with($pattern, '$');
            $literal = $end ? substr($pattern, 0, -1) : $pattern;
            $regex = '~^'.str_replace('\*', '.*', preg_quote($literal, '~')).($end ? '$' : '').'~D';
            $length = strlen(str_replace('*', '', $literal));
            $match = preg_match($regex, $path);
            if ($match === false) {
                return ['allowed' => false, 'reason' => 'robots_invalid'];
            }
            if ($match === 1 && ($length > $best || ($length === $best && $rule['allow']))) {
                $best = $length;
                $allowed = $rule['allow'];
            }
        }
        return ['allowed' => $allowed, 'reason' => $best < 0 ? 'robots_no_matching_rule' : ($allowed ? 'robots_allow' : 'robots_disallow')];
    }

    private function octets(string $value): string
    {
        $value = preg_replace_callback('/%([0-9a-f]{2})/i', static function (array $match): string {
            $char = chr(hexdec($match[1]));
            return preg_match('/[a-zA-Z0-9._~-]/', $char) ? $char : '%'.strtoupper($match[1]);
        }, $value);
        return preg_replace_callback('/[\x80-\xff]/', static fn (array $match): string => sprintf('%%%02X', ord($match[0])), $value);
    }
}
