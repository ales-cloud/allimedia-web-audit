<?php

declare(strict_types=1);

namespace App\Modules\Browser;

use App\Modules\Crawling\CrawlFailure;

final readonly class BrowserObservation
{
    /** @param list<array<string, mixed>> $viewports
     * @param array<string, int|null> $resources
     */
    private function __construct(public string $engine, public string $measuredAt, public array $viewports, public string $source, public array $resources)
    {
    }

    /** @param array<string, mixed> $data */
    public static function fromWire(array $data): self
    {
        $invalid = static fn () => throw new CrawlFailure('browser_invalid_response');
        if (($data['schema'] ?? null) !== 1 || !in_array($data['source'] ?? null, ['chromium_snapshot', 'chromium_live'], true)
            || ($data['sandbox']['verified'] ?? null) !== true || ($data['sandbox']['namespace'] ?? null) !== true || ($data['sandbox']['seccomp'] ?? null) !== true
            || !is_string($data['engine'] ?? null) || !preg_match('/^\d{1,3}(?:\.\d{1,6}){3}$/D', $data['engine'])
            || !is_string($data['measured_at'] ?? null) || !preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/D', $data['measured_at'])
            || !is_array($data['viewports'] ?? null) || count($data['viewports']) < 1 || count($data['viewports']) > 2) {
            $invalid();
        }
        $clean = [];
        $total = 0;
        $fileCount = 0;
        $networkTotal = $requestTotal = 0;
        $seen = [];
        foreach ($data['viewports'] as $viewport) {
            $key = $viewport['key'] ?? '';
            $size = config('browser_audit.viewports.'.$key);
            if (!is_string($key) || !is_array($size) || isset($seen[$key]) || ($viewport['width'] ?? null) !== $size[0] || ($viewport['height'] ?? null) !== $size[1]) {
                $invalid();
            }
            $seen[$key] = true;
            $live = $data['source'] === 'chromium_live';
            $state = $viewport['render_state'] ?? ($live ? null : 'offline');
            if (!in_array($state, $live ? ['complete', 'partial'] : ['offline'], true)) {
                $invalid();
            }
            $captured = $viewport['captured_at'] ?? $data['measured_at'];
            if (!is_string($captured) || !preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/D', $captured)) {
                $invalid();
            }
            $measure = [];
            foreach (['overflow_px', 'offscreen', 'small_text', 'small_targets', 'oversized_images', 'overflowing_forms', 'sampled_elements', 'document_height'] as $name) {
                $value = $viewport['measurement'][$name] ?? null;
                if (!is_int($value) || $value < 0 || $value > 1000000) {
                    $invalid();
                }
                $measure[$name] = $value;
            }
            foreach (['tight_spacing', 'covered_targets', 'navigation_hidden', 'navigation_total', 'responsive_image_issues'] as $name) {
                $value = $viewport['measurement'][$name] ?? null;
                if ($value !== null && (!is_int($value) || $value < 0 || $value > 2000)) {
                    $invalid();
                }
                $measure[$name] = $value;
            }
            $measure['elements'] = [];
            foreach (['offscreen', 'tight_spacing', 'covered_targets', 'responsive_image_issues'] as $name) {
                $items = $viewport['measurement']['elements'][$name] ?? [];
                if (!is_array($items) || count($items) > 3) {
                    $invalid();
                }
                $measure['elements'][$name] = array_map(self::rectangle(...), $items);
            }
            $metrics = [];
            $proof = $viewport['measurement']['proof'] ?? null;
            if ($proof !== null) {
                if (!is_array($proof) || !is_string($proof['element'] ?? null) || !preg_match('/^element-\d{1,4}$/D', $proof['element'])) {
                    $invalid();
                }
                $safeProof = ['element' => $proof['element']];
                foreach (['x', 'y', 'width', 'height'] as $coordinate) {
                    $value = $proof[$coordinate] ?? null;
                    if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value) || abs($value) > 1000000 || (in_array($coordinate, ['width', 'height'], true) && $value <= 0)) {
                        $invalid();
                    }
                    $safeProof[$coordinate] = $value;
                }
                $measure['proof'] = $safeProof;
            }
            foreach (['fcp_ms', 'lcp_ms', 'cls', 'long_tasks', 'ttfb_ms', 'inp_ms', 'render_ms', 'transferred_bytes', 'decoded_bytes'] as $name) {
                $value = $viewport['measurement']['metrics'][$name] ?? null;
                if ($value !== null && (!is_numeric($value) || !is_finite((float) $value) || $value < 0 || $value > 100000000)) {
                    $invalid();
                }
                $metrics[$name] = $value === null ? null : (float) $value;
            }
            // Replay podkladů není síťové ani field měření.
            $metrics['ttfb_ms'] = $metrics['inp_ms'] = $metrics['transferred_bytes'] = $metrics['decoded_bytes'] = null;
            $network = [];
            foreach (['requested', 'blocked', 'successful', 'script_errors'] as $name) {
                $value = $viewport['network'][$name] ?? null;
                if (!is_int($value) || $value < 0 || $value > 100000) {
                    $invalid();
                }
                $network[$name] = $value;
            }
            foreach (['errors', 'pending'] as $name) {
                $value = $viewport['network'][$name] ?? 0;
                if (!is_int($value) || $value < 0 || $value > 100000) {
                    $invalid();
                }
                $network[$name] = $value;
            }
            foreach (['transferred_bytes', 'decoded_bytes'] as $name) {
                $value = $live ? ($viewport['network'][$name] ?? null) : null;
                if ($live && (!is_int($value) || $value < 0 || $value > 4194304)) {
                    $invalid();
                }
                $network[$name] = $value;
            }
            $requestTotal += $network['requested'];
            $networkTotal += $network['transferred_bytes'] ?? 0;
            if ($network['requested'] > 40 || ($live && ($requestTotal > 40 || $networkTotal > 4194304))) {
                $invalid();
            }
            $network['failures'] = [];
            $failures = $viewport['network']['failures'] ?? [];
            if (!is_array($failures) || count($failures) > 20 || ($live && $state === 'complete' && ($network['blocked'] + $network['errors'] + $network['pending'] + $network['script_errors']) > 0)) {
                $invalid();
            }
            foreach ($failures as $failure) {
                if (!is_string($failure['reason'] ?? null) || !preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $failure['reason'])
                    || !is_string($failure['type'] ?? null) || !preg_match('/^[a-z]{1,20}$/D', $failure['type'])) {
                    $invalid();
                }
                $network['failures'][] = ['type' => $failure['type'], 'reason' => $failure['reason']];
            }
            $network['types'] = null;
            $javascriptState = $viewport['network']['javascript_state'] ?? null;
            if ($javascriptState !== null && !in_array($javascriptState, ['errors_observed', 'scripts_unavailable', 'external_scripts_observed', 'no_external_scripts_observed'], true)) {
                $invalid();
            }
            $network['javascript_state'] = $javascriptState;
            if (isset($viewport['network']['types'])) {
                if (!is_array($viewport['network']['types'])) {
                    $invalid();
                }
                $network['types'] = [];
                foreach (['document', 'stylesheet', 'image', 'media', 'font', 'script', 'texttrack', 'xhr', 'fetch', 'eventsource', 'websocket', 'manifest', 'other'] as $type) {
                    if (!array_key_exists($type, $viewport['network']['types'])) {
                        continue;
                    }
                    $value = $viewport['network']['types'][$type];
                    if (!is_int($value) || $value < 0 || $value > 100000) {
                        $invalid();
                    }
                    $network['types'][$type] = $value;
                }
            }
            $accessibility = ['violations' => [], 'incomplete' => [], 'passes' => [], 'inapplicable' => []];
            foreach (['violations', 'incomplete', 'passes', 'inapplicable'] as $kind) {
                if (!is_array($viewport['accessibility'][$kind] ?? null) || count($viewport['accessibility'][$kind]) > 100) {
                    $invalid();
                }
                foreach ($viewport['accessibility'][$kind] as $rule) {
                    $id = is_string($rule) ? $rule : ($rule['id'] ?? '');
                    if (!is_string($id) || !preg_match('/^[a-z][a-z0-9-]{1,80}$/D', $id)) {
                        $invalid();
                    }
                    if (in_array($kind, ['passes', 'inapplicable'], true)) {
                        $accessibility[$kind][] = $id;
                    } else {
                        if (!is_int($rule['count'] ?? null) || $rule['count'] < 0 || $rule['count'] > 100000) {
                            $invalid();
                        }
                        $criteria = $rule['wcag'] ?? [];
                        $elements = $rule['elements'] ?? [];
                        if (!is_array($criteria) || count($criteria) > 12 || !is_array($elements) || count($elements) > 3) {
                            $invalid();
                        }
                        foreach ($criteria as $criterion) {
                            if (!is_string($criterion) || !preg_match('/^wcag[1-4]\d{2,3}$/D', $criterion)) {
                                $invalid();
                            }
                        }
                        $accessibility[$kind][] = ['id' => $id, 'count' => $rule['count'], 'wcag' => $criteria, 'elements' => array_map(self::rectangle(...), $elements)];
                    }
                }
            }
            if (($viewport['accessibility']['version'] ?? null) !== '4.11.0') {
                $invalid();
            }
            $files = [];
            foreach (['screenshot', 'preview_screenshot', 'full_screenshot', 'proof_screenshot'] as $kind) {
                $encoded = $viewport[$kind] ?? null;
                if ($encoded === null && ($kind !== 'screenshot' || is_string($viewport['preview_screenshot'] ?? null))) {
                    continue;
                }
                if (!is_string($encoded) || strlen($encoded) > 1400000) {
                    $invalid();
                }
                $file = base64_decode($encoded, true);
                $image = $file === false ? false : @getimagesizefromstring($file);
                if ($file === false || strlen($file) > config('browser_audit.max_image_bytes') || $image === false || $image[2] !== IMAGETYPE_PNG || (!in_array($kind, ['proof_screenshot', 'preview_screenshot'], true) && $image[0] !== $size[0])
                    || ($kind === 'preview_screenshot' && (strlen($file) > 524288 || $image[0] > min(450, $size[0]) || $image[1] > min(280, $size[1])))
                    || ($kind === 'proof_screenshot' && ($proof === null || $image[0] > $size[0] || $image[1] > $size[1]))
                    || ($kind === 'screenshot' && $image[1] !== $size[1]) || $image[1] > config('browser_audit.max_full_height')) {
                    $invalid();
                }
                $total += strlen($file);
                if ($total > config('browser_audit.max_total_bytes') || ++$fileCount > config('browser_audit.max_screenshots')) {
                    $invalid();
                }
                $files[$kind] = $file;
            }
            $clean[] = ['key' => $key, 'width' => $size[0], 'height' => $size[1], 'render_state' => $state, 'captured_at' => $captured, 'measurement' => $measure, 'metrics' => $metrics,
                'network' => $network, 'accessibility' => $accessibility, 'files' => $files];
        }
        $resources = [];
        if (isset($data['resources']) && !is_array($data['resources'])) {
            $invalid();
        }
        foreach (['cpu_usec', 'memory_peak_sampled_bytes', 'pids_peak_sampled', 'duration_ms'] as $key) {
            $value = $data['resources'][$key] ?? null;
            if ($value !== null && (!is_int($value) || $value < 0 || $value > 2000000000)) {
                $invalid();
            }
            $resources[$key] = $value;
        }
        return new self($data['engine'], $data['measured_at'], $clean, $data['source'], $resources);
    }

    /** @return array<string, mixed> */
    public function facts(): array
    {
        return ['source' => $this->source, 'engine' => $this->engine, 'measured_at' => $this->measuredAt, 'resources' => $this->resources,
            'method_version' => $this->source === 'chromium_live' ? '7.1.0-broker.1' : '7.1.0-snapshot.1',
            'conditions' => ['network' => $this->source === 'chromium_live' ? 'brokered' : 'disabled', 'external_resources' => $this->source === 'chromium_live', 'cpu_emulation' => 'none', 'device_scale_factor' => 1, 'mobile_auto_zoom' => false, 'minimum_observation_ms' => 500],
            'viewports' => array_map(static function (array $viewport): array {
                unset($viewport['files']);
                return $viewport;
            }, $this->viewports)];
    }

    /** @return array{element: string, x: int|float, y: int|float, width: int|float, height: int|float} */
    private static function rectangle(mixed $value): array
    {
        if (!is_array($value) || !is_string($value['element'] ?? null) || !preg_match('/^element-\d{1,4}$/D', $value['element'])) {
            throw new CrawlFailure('browser_invalid_response');
        }
        $result = ['element' => $value['element']];
        foreach (['x', 'y', 'width', 'height'] as $key) {
            $number = $value[$key] ?? null;
            if ((!is_int($number) && !is_float($number)) || !is_finite((float) $number) || abs($number) > 1000000
                || (in_array($key, ['width', 'height'], true) && $number <= 0)) {
                throw new CrawlFailure('browser_invalid_response');
            }
            $result[$key] = $number;
        }
        return $result;
    }
}
