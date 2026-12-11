<?php

declare(strict_types=1);

namespace App\Modules\Crawling\Discovery;

use DOMXPath;

final class HtmlDocument
{
    public function parse(string $html): DOMXPath
    {
        // HTML parser nemá síťové načítání ani vykonávání JavaScriptu.
        $previous = libxml_use_internal_errors(true);
        try {
            $document = new \DOMDocument();
            $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_COMPACT | LIBXML_NOERROR | LIBXML_NOWARNING);
            return new DOMXPath($document);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /** @return list<string> */
    public function links(DOMXPath $xpath): array
    {
        $links = [];
        foreach ($xpath->query('//a[@href]') as $link) {
            assert($link instanceof \DOMElement);
            if (count($links) >= 200) {
                break;
            }
            $links[] = $link->getAttribute('href');
        }
        return $links;
    }
}
