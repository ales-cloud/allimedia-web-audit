<?php

declare(strict_types=1);

namespace App\Modules\Checks\Shared;

use App\Modules\Audit\Data\PageSnapshot;
use App\Modules\Crawling\Discovery\HtmlDocument;
use App\Modules\Security\UrlNormalizer;
use League\Uri\BaseUri;
use WeakMap;

final class HtmlFacts
{
    /** @var WeakMap<PageSnapshot, array<string, mixed>> */
    private WeakMap $cache;

    public function __construct()
    {
        $this->cache = new WeakMap();
    }

    /** @return array<string, mixed> */
    public function get(PageSnapshot $page): array
    {
        if ($page->facts !== null) {
            return $page->facts;
        }
        if (isset($this->cache[$page])) {
            return $this->cache[$page];
        }
        $xpath = (new HtmlDocument())->parse($page->html);
        $title = $xpath->query('//title');
        $description = $xpath->query('//meta[translate(@name,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz")="description"]');
        $canonical = $xpath->query('//link[contains(concat(" ",normalize-space(translate(@rel,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz"))," ")," canonical ")]');
        $levels = [];
        $empty = 0;
        foreach ($xpath->query('//h1|//h2|//h3|//h4|//h5|//h6') as $heading) {
            $levels[] = (int) substr($heading->nodeName, 1);
            $empty += trim($heading->textContent) === '' ? 1 : 0;
        }
        $skips = 0;
        $previous = 0;
        foreach ($levels as $level) {
            if ($level > $previous + 1) {
                $skips++;
            }
            $previous = $level;
        }
        $internal = $external = 0;
        $links = [];
        $host = (new UrlNormalizer())->normalize($page->url)->host;
        foreach ((new HtmlDocument())->links($xpath) as $href) {
            try {
                $url = (new UrlNormalizer())->normalize((string) BaseUri::from($page->url)->resolve($href));
                if ($url->host === $host) {
                    $internal++;
                    $links[] = $url->value;
                } else {
                    $external++;
                }
            } catch (\Throwable) {
                continue;
            }
        }
        $noindex = false;
        foreach ($xpath->query('//meta[translate(@name,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz")="robots"]') as $meta) {
            assert($meta instanceof \DOMElement);
            $noindex = $noindex || (bool) preg_match('/(?:^|[,\s])(?:noindex|none)(?:$|[,\s])/i', $meta->getAttribute('content'));
        }
        $canonicalValid = false;
        if ($canonical->length === 1) {
            try {
                $element = $canonical->item(0);
                assert($element instanceof \DOMElement);
                if (trim($element->getAttribute('href')) === '') {
                    throw new \InvalidArgumentException();
                }
                (new UrlNormalizer())->normalize((string) BaseUri::from($page->url)->resolve($element->getAttribute('href')));
                $canonicalValid = true;
            } catch (\Throwable) {
            }
        }
        $descriptionElement = $description->item(0);
        $descriptionText = $descriptionElement instanceof \DOMElement ? $descriptionElement->getAttribute('content') : '';
        $structured = new StructuredDataAnalysis();
        $structuredFacts = $structured->extract($xpath, $page);
        return $this->cache[$page] = array_merge(
            [
            'title_count' => $title->length, 'title_length' => mb_strlen(trim($title->item(0)->textContent ?? '')),
            'description_count' => $description->length, 'description_length' => mb_strlen(trim($descriptionText)),
            'h1' => count(array_filter($levels, static fn (int $level): bool => $level === 1)),
            'h2' => count(array_filter($levels, static fn (int $level): bool => $level === 2)),
            'h3' => count(array_filter($levels, static fn (int $level): bool => $level === 3)),
            'heading_skips' => $skips, 'empty_headings' => $empty, 'noindex' => $noindex,
            'canonical_count' => $canonical->length, 'canonical_valid' => $canonicalValid,
            'internal_links' => $internal, 'external_links' => $external, 'links' => array_values(array_unique($links)),
        ],
            (new PageAnalysis())->extract($xpath, $page),
            (new DocumentAnalysis())->extract($xpath, $page),
            ['transport' => (new \App\Modules\Checks\Technical\TransportAnalysis())->extract($page), 'structured' => $structuredFacts,
                'aeo_content' => (new \App\Modules\Checks\AEO\ContentAnalysis())->extract($xpath), 'aeo_entities' => $structured->aeo($xpath, $page)]
        );
    }
}
