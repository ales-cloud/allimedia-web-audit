<?php

declare(strict_types=1);

namespace App\Modules\Security;

use App\Modules\Crawling\CrawlFailure;
use League\Uri\BaseUri;
use League\Uri\Uri;

final class UrlSafetyPolicy
{
    public function resolve(string $reference, string $base, string $host, string $kind = 'html'): NormalizedUrl
    {
        $url = (new UrlNormalizer())->normalize((string) BaseUri::from($base)->resolve($reference));
        $this->assertAllowed($url, $host, $kind);
        return $url;
    }

    public function assertAllowed(NormalizedUrl $url, string $host, string $kind = 'html'): void
    {
        if ($url->host !== $host) {
            throw new CrawlFailure('out_of_scope');
        }
        $uri = Uri::new($url->value);
        $path = rawurldecode($uri->getPath());
        if ($uri->getQuery() !== null || str_contains($path, '%') || str_contains($path, '\\') || str_contains($path, ';')
            || preg_match('/[\x00-\x1f\x7f]/', $path)
            || preg_match('~(?:^|/)(?:wp-admin|wp-login|login|logout|signin|signout|admin|cart|checkout|kosik|pokladna|delete|remove|unsubscribe|reset|activate|calendar)(?:[./_-]|$)~i', $path)
            || ($kind !== 'image' && preg_match('~\.(?:pdf|zip|png|jpe?g|webp|gif|avif|ico|svg|mp4|css|js)$~i', $path))
            || ($kind === 'image' && !preg_match('~\.(?:png|jpe?g|webp|gif|avif|ico)$~i', $path))
            || substr_count($path, '/') > 12 || strlen($path) > 1024) {
            throw new CrawlFailure('unsafe_discovery_url');
        }
    }

    public function display(string $url): string
    {
        return app(\App\Modules\Reports\SafeReportUrl::class)->format($url);
    }
}
