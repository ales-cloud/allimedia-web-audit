<?php

declare(strict_types=1);

namespace App\Modules\Checks\Shared;

use App\Modules\Audit\Data\PageSnapshot;
use App\Modules\Security\UrlNormalizer;
use DOMElement;
use DOMXPath;
use League\Uri\BaseUri;

final class DocumentAnalysis
{
    /** @return array<string, mixed> */
    public function extract(DOMXPath $xpath, PageSnapshot $page): array
    {
        $result = ['favicon_count' => 0, 'favicon_invalid' => 0, 'charset_count' => 0, 'charset_valid' => false,
            'viewport_count' => 0, 'viewport_valid' => false, 'mixed_content' => 0, 'social_mismatch' => false, 'social_comparable' => false];
        $charsets = [];
        foreach ($xpath->query('//meta|//link') as $node) {
            assert($node instanceof DOMElement);
            if ($node->hasAttribute('charset')) {
                $charsets[] = strtolower(trim($node->getAttribute('charset')));
            }
            if (strtolower($node->getAttribute('http-equiv')) === 'content-type' && preg_match('/charset\s*=\s*([a-z0-9_-]+)/i', $node->getAttribute('content'), $match)) {
                $charsets[] = strtolower($match[1]);
            }
            if (strtolower($node->getAttribute('name')) === 'viewport') {
                $result['viewport_count']++;
                $value = strtolower($node->getAttribute('content'));
                $result['viewport_valid'] = (bool) preg_match('/(?:^|[,;])\s*width\s*=\s*device-width\s*(?:[,;]|$)/', $value)
                    && !preg_match('/user-scalable\s*=\s*(?:no|0)\b|maximum-scale\s*=\s*(?:0(?:\.\d+)?|1(?:\.0+)?)\s*(?:[,;]|$)/', $value);
            }
            $rel = preg_split('/\s+/', strtolower(trim($node->getAttribute('rel'))));
            if ($node->tagName === 'link' && in_array('icon', $rel, true)) {
                $result['favicon_count']++;
                try {
                    $reference = trim($node->getAttribute('href'));
                    if ($reference === '') {
                        throw new \InvalidArgumentException();
                    }
                    (new UrlNormalizer())->normalize((string) BaseUri::from($page->url)->resolve($reference));
                } catch (\Throwable) {
                    $result['favicon_invalid']++;
                }
            }
        }
        $httpType = implode(';', $page->headers['content-type'] ?? []);
        $httpCharset = preg_match('/charset\s*=\s*"?([a-z0-9_-]+)/i', $httpType, $match) ? strtolower($match[1]) : null;
        $result['charset_count'] = count($charsets) ?: ($httpCharset !== null ? 1 : 0);
        $declarations = array_map(static fn (string $value): string => $value === 'utf8' ? 'utf-8' : $value, [...$charsets, ...($httpCharset === null ? [] : [$httpCharset])]);
        $result['charset_valid'] = count(array_unique($declarations)) === 1 && (bool) preg_match('/^[a-z0-9][a-z0-9._-]{0,39}$/D', $declarations[0] ?? '');
        try {
            $result['charset_valid'] = $result['charset_valid'] && @iconv($declarations[0] ?? '', 'UTF-8', '') !== false;
        } catch (\ValueError) {
            $result['charset_valid'] = false;
        }
        $root = $xpath->query('//html')->item(0);
        $lang = $root instanceof DOMElement ? trim($root->getAttribute('lang')) : '';
        $result['lang_present'] = $lang !== '';
        $result['lang_valid'] = (bool) preg_match('/^(?:[a-z]{2,3}(?:-[a-z]{3}){0,3}|[a-z]{4,8})(?:-[a-z]{4})?(?:-[a-z]{2}|-\d{3})?(?:-[a-z0-9]{5,8}|-\d[a-z0-9]{3})*(?:-[0-9a-wy-z](?:-[a-z0-9]{2,8})+)*(?:-x(?:-[a-z0-9]{1,8})+)?$|^x(?:-[a-z0-9]{1,8})+$/iD', $lang);
        $body = clone $xpath->document;
        $content = new DOMXPath($body);
        foreach ($content->query('//script|//style|//template|//noscript|//nav|//header|//footer') as $node) {
            $node->parentNode?->removeChild($node);
        }
        $bodyNode = $content->query('//body')->item(0);
        $text = $bodyNode instanceof DOMElement ? $bodyNode->textContent : '';
        $result['word_count'] = preg_match_all('/[\p{L}\p{N}]+(?:[\x27-][\p{L}\p{N}]+)*/u', $text);
        foreach ($xpath->query('//script[@src]|//img[@src]|//iframe[@src]|//audio[@src]|//video[@src]|//source[@src]|//link[@href]') as $i => $node) {
            if ($i >= 500) {
                break;
            }
            assert($node instanceof DOMElement);
            if ($node->tagName === 'link' && !array_intersect(preg_split('/\s+/', strtolower($node->getAttribute('rel'))), ['stylesheet', 'icon', 'preload'])) {
                continue;
            }
            $result['mixed_content'] += str_starts_with(strtolower(trim($node->getAttribute($node->tagName === 'link' ? 'href' : 'src'))), 'http://') ? 1 : 0;
        }
        $canonicals = $xpath->query('//link[contains(concat(" ",normalize-space(translate(@rel,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz"))," ")," canonical ")]');
        $ogs = $xpath->query('//meta[translate(@property,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz")="og:url"]');
        $canonical = $canonicals->length === 1 ? $canonicals->item(0) : null;
        $og = $ogs->length === 1 ? $ogs->item(0) : null;
        if ($canonical instanceof DOMElement && $og instanceof DOMElement) {
            try {
                $a = (new UrlNormalizer())->normalize((string) BaseUri::from($page->url)->resolve($canonical->getAttribute('href')))->value;
                $b = (new UrlNormalizer())->normalize((string) BaseUri::from($page->url)->resolve($og->getAttribute('content')))->value;
                $result['social_comparable'] = trim($canonical->getAttribute('href')) !== '' && trim($og->getAttribute('content')) !== '';
                $result['social_mismatch'] = $a !== $b;
            } catch (\Throwable) {
            }
        }
        return $result;
    }
}
