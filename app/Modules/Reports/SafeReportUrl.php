<?php

declare(strict_types=1);

namespace App\Modules\Reports;

use App\Modules\Security\UrlNormalizer;

final class SafeReportUrl
{
    public function format(string $url): string
    {
        $id = substr(hash('sha256', $url), 0, 12);
        try {
            $normalized = app(UrlNormalizer::class)->normalize($url);
            $host = $normalized->host;
            $scheme = parse_url($normalized->value, PHP_URL_SCHEME);
            if (filter_var($host, FILTER_VALIDATE_IP) || !str_contains($host, '.') || preg_match('/(?:^|\.)(?:localhost|local|internal|test|invalid)$/i', $host)) {
                return '[interní URL skryta; stránka '.$id.']';
            }
            $path = parse_url($normalized->value, PHP_URL_PATH) ?: '/';
            $decoded = rawurldecode($path);
            if (strlen($path) > 1024 || str_contains($decoded, '%') || preg_match('~[\x00-\x20\x7f<>"\x27@`\\\\]|(?:^|/)(?:admin|wp-admin|login|logout|account|ucet|reset|activate|private|soukrome|token|session)(?:[./_-]|$)|[a-f0-9]{24,}|[A-Za-z0-9_-]{32,}|\d{8,}~iu', $decoded)) {
                return $scheme.'://'.$host.'/[cesta skryta: možný citlivý údaj; stránka '.$id.']';
            }
            return $scheme.'://'.$host.$path.(parse_url($url, PHP_URL_QUERY) !== null ? ' [query odstraněno]' : '');
        } catch (\Throwable) {
            return '[nebezpečná URL skryta; stránka '.$id.']';
        }
    }
}
