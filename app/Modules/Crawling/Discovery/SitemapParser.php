<?php

declare(strict_types=1);

namespace App\Modules\Crawling\Discovery;

use App\Modules\Crawling\CrawlFailure;
use XMLReader;

final class SitemapParser
{
    /** @return array{kind: string, urls: list<string>, alternates: array<string, list<array{language: string, href: string}>>} */
    public function parse(string $body, bool $gzip = false): array
    {
        $max = (int) config('audit_pipeline.max_xml_bytes');
        if ($gzip) {
            if (strlen($body) > config('audit_pipeline.max_gzip_bytes')) {
                throw new CrawlFailure('gzip_limit');
            }
            $inflater = inflate_init(ZLIB_ENCODING_GZIP);
            $decoded = '';
            for ($offset = 0; $offset < strlen($body); $offset += 1024) {
                $chunk = @inflate_add($inflater, substr($body, $offset, 1024), ZLIB_SYNC_FLUSH);
                if ($chunk === false || strlen($decoded) + strlen($chunk) > $max
                    || strlen($decoded) + strlen($chunk) > max(1, strlen($body)) * config('audit_pipeline.max_gzip_ratio')) {
                    throw new CrawlFailure('gzip_limit');
                }
                $decoded .= $chunk;
            }
            if (inflate_get_status($inflater) !== ZLIB_STREAM_END || inflate_get_read_len($inflater) !== strlen($body)) {
                throw new CrawlFailure('invalid_gzip');
            }
            $body = $decoded;
        }
        if ($body === '' || strlen($body) > $max || preg_match('/<!\s*(?:DOCTYPE|ENTITY)/i', $body) || str_contains($body, "\0")) {
            throw new CrawlFailure('unsafe_xml');
        }
        $previous = libxml_use_internal_errors(true);
        $reader = new XMLReader();
        $urls = [];
        $kind = '';
        $alternates = [];
        $entry = null;
        $entryAlternates = [];
        $parent = '';
        try {
            if (!$reader->XML($body, 'UTF-8', LIBXML_NONET | LIBXML_COMPACT)) {
                throw new CrawlFailure('invalid_xml');
            }
            $reader->setParserProperty(XMLReader::LOADDTD, false);
            $reader->setParserProperty(XMLReader::SUBST_ENTITIES, false);
            while ($reader->read()) {
                if ($reader->nodeType === XMLReader::DOC_TYPE || $reader->depth > 4) {
                    throw new CrawlFailure('unsafe_xml');
                }
                if ($reader->nodeType === XMLReader::ELEMENT && $reader->depth === 0) {
                    $kind = $reader->localName;
                    if (!in_array($kind, ['urlset', 'sitemapindex'], true) || !in_array($reader->namespaceURI, ['', 'http://www.sitemaps.org/schemas/sitemap/0.9'], true)) {
                        throw new CrawlFailure('invalid_xml');
                    }
                }
                if ($reader->nodeType === XMLReader::ELEMENT && $reader->depth === 1) {
                    $parent = $reader->localName;
                    $entry = null;
                    $entryAlternates = [];
                }
                if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'loc' && $reader->depth === 2
                    && $parent === ($kind === 'urlset' ? 'url' : 'sitemap')
                    && in_array($reader->namespaceURI, ['', 'http://www.sitemaps.org/schemas/sitemap/0.9'], true)) {
                    $value = trim($reader->readString());
                    if (strlen($value) <= 2048 && count($urls) < config('audit_pipeline.max_discovered')) {
                        $urls[] = $value;
                        $entry = $value;
                    }
                }
                if ($kind === 'urlset' && $parent === 'url' && $reader->nodeType === XMLReader::ELEMENT && $reader->depth === 2
                    && $reader->localName === 'link' && $reader->namespaceURI === 'http://www.w3.org/1999/xhtml'
                    && strtolower($reader->getAttribute('rel') ?? '') === 'alternate' && count($entryAlternates) < 100) {
                    $href = $reader->getAttribute('href') ?? '';
                    $language = $reader->getAttribute('hreflang') ?? '';
                    if (strlen($href) <= 2048 && strlen($language) <= 32) {
                        $entryAlternates[] = ['language' => $language, 'href' => $href];
                    }
                }
                if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->depth === 1 && $entry !== null && $entryAlternates !== []) {
                    $alternates[$entry] = $entryAlternates;
                }
            }
            if ($kind === '' || libxml_get_errors() !== []) {
                throw new CrawlFailure('invalid_xml');
            }
            return ['kind' => $kind, 'urls' => $urls, 'alternates' => $alternates];
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }
}
