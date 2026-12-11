<?php

declare(strict_types=1);

namespace App\Modules\Integrations\PageSpeed;

use App\Modules\Crawling\CrawlFailure;

final readonly class PageSpeedResult
{
    /** @param array<string, float|null> $lab
     * @param array<string, int> $field
     */
    private function __construct(public string $strategy, public string $version, public array $lab, public array $field)
    {
    }

    /** @param array<string, mixed> $payload */
    public static function fromFixture(array $payload, string $strategy): self
    {
        if (!in_array($strategy, ['mobile', 'desktop'], true) || strlen(json_encode($payload, JSON_THROW_ON_ERROR)) > config('pagespeed.max_response_bytes')) {
            throw new CrawlFailure('pagespeed_invalid_response');
        }
        $lighthouse = $payload['lighthouseResult'] ?? [];
        $version = $lighthouse['lighthouseVersion'] ?? '';
        if (!is_string($version) || !preg_match('/^\d+\.\d+\.\d+$/D', $version) || isset($payload['error']) || isset($lighthouse['runtimeError'])) {
            throw new CrawlFailure('pagespeed_unavailable');
        }
        $lab = [];
        foreach (['first-contentful-paint', 'largest-contentful-paint', 'cumulative-layout-shift', 'total-blocking-time', 'server-response-time'] as $key) {
            $value = $lighthouse['audits'][$key]['numericValue'] ?? null;
            $lab[$key] = is_int($value) || is_float($value) ? (is_finite((float) $value) && $value >= 0 ? (float) $value : null) : null;
        }
        $field = [];
        foreach (['LARGEST_CONTENTFUL_PAINT_MS', 'CUMULATIVE_LAYOUT_SHIFT_SCORE', 'INTERACTION_TO_NEXT_PAINT', 'FIRST_CONTENTFUL_PAINT_MS', 'EXPERIMENTAL_TIME_TO_FIRST_BYTE'] as $key) {
            $value = $payload['loadingExperience']['metrics'][$key]['percentile'] ?? null;
            if (is_int($value) && $value >= 0) {
                $field[$key] = $value;
            }
        }
        return new self($strategy, $version, $lab, $field);
    }
}
