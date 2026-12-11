<?php

declare(strict_types=1);

namespace App\Modules\Checks\Technical;

use DOMElement;
use DOMXPath;

final class TechnologyDetector
{
    /** @param array<string, list<string>> $headers
     * @return list<array{name: string, category: string, confidence: float, source: string, version: ?string, signature: string}>
     */
    public function detect(DOMXPath $xpath, array $headers): array
    {
        $signals = ['generator' => [], 'asset' => [], 'attribute' => [], 'class' => [], 'header_name' => array_keys($headers),
            'server' => $headers['server'] ?? [], 'powered_by' => $headers['x-powered-by'] ?? [], 'cookie_name' => [], 'style_banner' => []];
        foreach ($headers['set-cookie'] ?? [] as $value) {
            $signals['cookie_name'][] = explode('=', $value, 2)[0];
        }
        foreach ($xpath->query('//meta|//script|//link|//style|//*[@data-wf-site or @data-wf-page or @ng-version or @data-reactroot or @data-reactid]') as $i => $node) {
            if ($i >= 1000) {
                break;
            }
            assert($node instanceof DOMElement);
            if ($node->tagName === 'style') {
                $signals['style_banner'][] = substr(ltrim($node->textContent), 0, 128);
            }
            if ($node->tagName === 'meta' && strtolower($node->getAttribute('name')) === 'generator') {
                $signals['generator'][] = mb_substr($node->getAttribute('content'), 0, 128);
            }
            if ($node->tagName === 'script' || $node->tagName === 'link') {
                $signals['asset'][] = substr($node->getAttribute($node->tagName === 'script' ? 'src' : 'href'), 0, 2048);
                foreach (preg_split('/\s+/', $node->getAttribute('class')) as $class) {
                    $signals['class'][] = $class;
                }
            }
            foreach ($node->attributes as $attr) {
                $signals['attribute'][] = $attr->name;
            }
        }
        $found = [];
        foreach (config('technology_signatures') as $signature) {
            [$name, $category, $source, $pattern, $confidence] = $signature;
            foreach ($signals[$source] ?? [] as $value) {
                if (preg_match($pattern, $value) !== 1 || ($found[$name]['confidence'] ?? 0) >= $confidence) {
                    continue;
                }
                $version = ($signature[5] ?? false) && preg_match('/\s(\d+(?:\.\d+){1,3})(?:\s|$)/D', $value, $match) ? $match[1] : null;
                $found[$name] = ['name' => $name, 'category' => $category, 'confidence' => (float) $confidence, 'source' => $source, 'version' => $version, 'signature' => $pattern];
            }
        }
        return array_values($found);
    }
}
