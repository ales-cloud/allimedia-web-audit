<?php

declare(strict_types=1);

namespace App\Modules\Checks\Shared;

use App\Modules\Audit\Data\PageSnapshot;
use App\Modules\Checks\Technical\TechnologyDetector;
use App\Modules\Security\UrlNormalizer;
use App\Modules\Security\UrlSafetyPolicy;
use DOMElement;
use DOMXPath;
use League\Uri\BaseUri;

final class PageAnalysis
{
    /** @return array<string, mixed> */
    public function extract(DOMXPath $xpath, PageSnapshot $page): array
    {
        $f = ['link_targets' => [], 'image_targets' => [], 'alternates' => [], 'empty_links' => 0, 'empty_anchors' => 0, 'generic_anchors' => 0,
            'duplicate_links' => 0, 'image_count' => 0, 'missing_alt' => 0, 'empty_alt' => 0, 'decorative' => 0, 'suspicious_alt' => 0, 'duplicate_alt' => 0,
            'missing_dimensions' => 0, 'lazy_images' => 0, 'canonical_hash' => null, 'canonical_mismatch' => false, 'robots_conflicts' => 0,
            'hreflang_invalid' => 0, 'hreflang_duplicates' => 0, 'hreflang_conflicts' => 0, 'x_default' => 0];
        $metas = [];
        $robots = [];
        foreach ($xpath->query('//meta') as $meta) {
            assert($meta instanceof DOMElement);
            $key = strtolower(trim($meta->getAttribute('property') ?: $meta->getAttribute('name')));
            $value = trim($meta->getAttribute('content'));
            $metas[$key][] = $value;
            if (in_array($key, ['robots', 'googlebot'], true)) {
                $robots[$key][] = strtolower($value);
            }
        }
        foreach (['og:title', 'og:description', 'og:image', 'og:url', 'twitter:card'] as $key) {
            $f[str_replace(':', '_', $key)] = count(array_filter($metas[$key] ?? [], static fn (string $v): bool => $v !== ''));
        }
        $f['twitter_valid'] = in_array(strtolower($metas['twitter:card'][0] ?? ''), ['summary', 'summary_large_image', 'app', 'player'], true);
        foreach (['og:image', 'og:url'] as $key) {
            $f[str_replace(':', '_', $key).'_valid'] = $this->url($metas[$key][0] ?? '', $page->url) !== null;
        }
        $headerRobots = [];
        foreach ($page->headers['x-robots-tag'] ?? [] as $value) {
            if (preg_match('/^([a-z_-]+):\s*(.*)$/i', $value, $match)) {
                if (strtolower($match[1]) === 'googlebot') {
                    $robots['googlebot'][] = strtolower($match[2]);
                }
            } else {
                $headerRobots[] = strtolower($value);
            }
        }
        $general = implode(',', [...($robots['robots'] ?? []), ...$headerRobots]);
        $f['effective_noindex'] = false;
        foreach ([$general, $general.','.implode(',', $robots['googlebot'] ?? [])] as $directives) {
            $tokens = preg_split('/[,\s]+/', $directives, -1, PREG_SPLIT_NO_EMPTY);
            $noindex = count(array_intersect($tokens, ['noindex', 'none'])) > 0;
            $f['effective_noindex'] = $f['effective_noindex'] || $noindex;
            $f['robots_conflicts'] += ($noindex && count(array_intersect($tokens, ['index', 'all'])) > 0) ? 1 : 0;
            $f['robots_conflicts'] += (count(array_intersect($tokens, ['nofollow', 'none'])) > 0 && count(array_intersect($tokens, ['follow', 'all'])) > 0) ? 1 : 0;
        }
        $titles = $xpath->query('//title');
        $f['title_fingerprint'] = $this->fingerprint(trim($titles->item(0)->textContent ?? ''));
        $f['description_fingerprint'] = $this->fingerprint($metas['description'][0] ?? '');
        $seen = [];
        foreach ($xpath->query('//a') as $i => $a) {
            if ($i >= 200) {
                break;
            }
            assert($a instanceof DOMElement);
            $href = trim($a->getAttribute('href'));
            if ($href === '' || $href === '#') {
                $technicalAnchor = !$a->hasAttribute('href') && ($a->hasAttribute('id') || $a->hasAttribute('name')) && trim($a->textContent) === '';
                $button = strtolower($a->getAttribute('role')) === 'button' || $a->hasAttribute('aria-controls');
                $f['empty_links'] += !$technicalAnchor && !$button ? 1 : 0;
                continue;
            }
            $target = $this->safe($href, $page->url);
            if ($target === null) {
                continue;
            }
            $anchor = trim($a->textContent.' '.$a->getAttribute('aria-label'));
            foreach ($a->getElementsByTagName('img') as $img) {
                $anchor .= trim($img->getAttribute('alt'));
            }
            $f['empty_anchors'] += trim($anchor) === '' ? 1 : 0;
            $f['generic_anchors'] += preg_match('/^(?:zde|klikněte|více|here|click here|read more)$/iu', trim($anchor)) ? 1 : 0;
            $f['duplicate_links'] += isset($seen[$target]) ? 1 : 0;
            $seen[$target] = true;
        }
        $f['link_targets'] = array_keys($seen);
        $altImages = [];
        foreach ($xpath->query('//img') as $i => $img) {
            if ($i >= 200) {
                break;
            }
            assert($img instanceof DOMElement);
            $f['image_count']++;
            $alt = trim($img->getAttribute('alt'));
            $decorative = $img->hasAttribute('alt') && $alt === '' && (in_array(strtolower($img->getAttribute('role')), ['presentation', 'none'], true) || $img->getAttribute('aria-hidden') === 'true');
            $f['missing_alt'] += !$img->hasAttribute('alt') ? 1 : 0;
            $f['empty_alt'] += $img->hasAttribute('alt') && $alt === '' ? 1 : 0;
            $f['decorative'] += $decorative ? 1 : 0;
            $f['suspicious_alt'] += preg_match('/^(?:(?:img|dsc|image|photo|whatsapp)[ _-]?\d*|.+\.(?:png|jpe?g|webp|gif))$/iu', $alt) ? 1 : 0;
            $style = strtolower($img->getAttribute('style'));
            $inlineSize = preg_match('/(?:^|;)\s*width\s*:\s*[1-9][0-9.]*px\s*(?:;|$)/', $style)
                && preg_match('/(?:^|;)\s*height\s*:\s*[1-9][0-9.]*px\s*(?:;|$)/', $style);
            $ratio = preg_match('/(?:^|;)\s*aspect-ratio\s*:\s*[1-9][0-9.]*\s*\/\s*[1-9][0-9.]*\s*(?:;|$)/', $style)
                && preg_match('/(?:^|;)\s*(?:width|height)\s*:\s*[1-9][0-9.]*px\s*(?:;|$)/', $style);
            $htmlSize = preg_match('/^[1-9]\d*$/D', $img->getAttribute('width')) && preg_match('/^[1-9]\d*$/D', $img->getAttribute('height'));
            $f['missing_dimensions'] += !$htmlSize && !$inlineSize && !$ratio ? 1 : 0;
            $f['lazy_images'] += strtolower($img->getAttribute('loading')) === 'lazy' ? 1 : 0;
            $src = $img->getAttribute('src');
            $target = $this->safe($src, $page->url, 'image');
            if ($target !== null) {
                $f['image_targets'][] = $target;
            }
            $absolute = $this->url($src, $page->url);
            if ($alt !== '' && $absolute !== null) {
                $altImages[$this->fingerprint($alt)][hash('sha256', $absolute)] = true;
            }
        }
        $f['image_targets'] = array_values(array_unique($f['image_targets']));
        $f['duplicate_alt'] = count(array_filter($altImages, static fn (array $images): bool => count($images) > 1));
        foreach ($xpath->query('//link') as $link) {
            assert($link instanceof DOMElement);
            $rel = preg_split('/\s+/', strtolower(trim($link->getAttribute('rel'))));
            if (in_array('canonical', $rel, true)) {
                $canonical = $this->url($link->getAttribute('href'), $page->url);
                if ($canonical !== null) {
                    $f['canonical_hash'] = hash('sha256', $canonical);
                    $f['canonical_mismatch'] = $canonical !== $page->url;
                }
            }
            if (in_array('alternate', $rel, true) && $link->hasAttribute('hreflang') && count($f['alternates']) < 100) {
                $f['alternates'][] = (new Hreflang())->reference($link->getAttribute('hreflang'), $link->getAttribute('href'), $page->url);
            }
        }
        $f = array_merge($f, (new Hreflang())->metrics($f['alternates']));
        $f['technologies'] = (new TechnologyDetector())->detect($xpath, $page->headers);
        return $f;
    }

    private function fingerprint(string $value): ?string
    {
        $value = mb_strtolower(preg_replace('/\s+/u', ' ', trim($value)) ?? '');
        return $value === '' ? null : hash_hmac('sha256', $value, config('app.key'));
    }

    private function url(string $reference, string $base): ?string
    {
        try {
            return trim($reference) === '' ? null : (new UrlNormalizer())->normalize((string) BaseUri::from($base)->resolve($reference))->value;
        } catch (\Throwable) {
            return null;
        }
    }

    private function safe(string $reference, string $base, string $kind = 'html'): ?string
    {
        try {
            $url = $this->url($reference, $base);
            if ($url === null) {
                return null;
            }
            (new UrlSafetyPolicy())->assertAllowed((new UrlNormalizer())->normalize($url), (new UrlNormalizer())->normalize($base)->host, $kind);
            return $url;
        } catch (\Throwable) {
            return null;
        }
    }
}
