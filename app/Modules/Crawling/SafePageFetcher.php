<?php

declare(strict_types=1);

namespace App\Modules\Crawling;

use App\Modules\Crawling\Contracts\DnsResolver;
use App\Modules\Crawling\Contracts\HttpTransport;
use App\Modules\Crawling\Contracts\PageFetcher;
use App\Modules\Crawling\Data\FetchResult;
use App\Modules\Crawling\Network\PublicIpPolicy;
use App\Modules\Security\NormalizedUrl;
use App\Modules\Security\ProtectedDomainPolicy;
use App\Modules\Security\UrlNormalizer;
use InvalidArgumentException;
use League\Uri\BaseUri;
use Closure;
use App\Modules\Security\UrlSafetyPolicy;

final class SafePageFetcher implements PageFetcher
{
    public function __construct(
        private UrlNormalizer $normalizer,
        private ProtectedDomainPolicy $domains,
        private DnsResolver $dns,
        private PublicIpPolicy $ips,
        private HttpTransport $transport,
        private FetchLimits $limits,
        private ServerBudget $budget,
    ) {
    }

    public function fetch(NormalizedUrl $url, bool $allowProtected = false): FetchResult
    {
        return $this->fetchResource($url, $allowProtected);
    }

    public function fetchResource(NormalizedUrl $url, bool $allowProtected = false, string $kind = 'html', ?string $scopeHost = null, ?Closure $permit = null, ?BrowserResourcePolicy $browserPolicy = null): FetchResult
    {
        $start = hrtime(true);
        $original = $url->value;
        $current = $url;
        $redirects = [];
        $visited = [];
        $bytes = 0;
        $response = null;
        $contentType = null;
        $charset = null;
        try {
            $browserType = str_starts_with($kind, 'browser_') ? substr($kind, 8) : null;
            if (!in_array($kind, ['html', 'robots', 'sitemap', 'image', 'llms'], true) && ($browserPolicy === null || !isset(BrowserResourcePolicy::MIME[$browserType]))) {
                throw new CrawlFailure('invalid_request');
            }
            for ($hop = 0; $hop <= $this->limits->maxRedirects; $hop++) {
                $response = null;
                $contentType = null;
                $charset = null;
                $current = $this->normalizer->normalize($current->value);
                if ($browserType !== null) {
                    $browserPolicy->assertAllowed($current, $browserType);
                }
                if ($scopeHost !== null) {
                    (new UrlSafetyPolicy())->assertAllowed($current, $scopeHost, $kind);
                }
                if (!$allowProtected) {
                    $this->domains->assertPublicAllowed($current);
                }
                if (isset($visited[$current->value])) {
                    throw new CrawlFailure('redirect_loop');
                }
                $visited[$current->value] = true;
                $addresses = $this->dns->resolve($current->host);
                if ($addresses === [] || count($addresses) > 32) {
                    throw new CrawlFailure('dns_failed');
                }
                foreach ($addresses as $ip) {
                    $this->ips->assertAllowed($ip);
                }
                $ip = $addresses[0];
                for ($attempt = 1; ; $attempt++) {
                    $remaining = (int) ($this->limits->jobTimeoutSeconds * 1000 - (hrtime(true) - $start) / 1000000);
                    if ($remaining <= 0) {
                        throw new CrawlFailure('job_timeout');
                    }
                    $this->budget->consume('host:'.$current->host, $this->limits->requestsPerServerMinute);
                    $this->budget->consume('ip:'.$ip, $this->limits->requestsPerServerMinute);
                    if ($permit !== null) {
                        $permit($current, $ip, $this->limits->maxBodyBytes + $this->limits->maxHeaderBytes);
                    }
                    try {
                        $response = $this->transport->request($current, $ip, $remaining, $kind === 'image' ? 'HEAD' : 'GET');
                        break;
                    } catch (CrawlFailure $exception) {
                        if ($attempt >= $this->limits->maxAttempts || !in_array($exception->reason, ['timeout', 'connection_failed'], true)) {
                            throw $exception;
                        }
                        usleep($this->limits->retryDelayMs * 1000);
                    }
                }
                $bytes += $response->transferredBytes;
                if ($bytes > ($this->limits->maxBodyBytes + $this->limits->maxHeaderBytes) * ($this->limits->maxRedirects + 1)) {
                    throw new CrawlFailure('response_too_large');
                }
                if (in_array($response->status, [301, 302, 303, 307, 308], true)) {
                    $location = $response->headers['location'][0] ?? '';
                    if ($location === '' || count($response->headers['location'] ?? []) !== 1 || preg_match('/[\x00-\x20\x7f\\\\]/', $location)) {
                        throw new CrawlFailure('invalid_redirect');
                    }
                    $next = $this->normalizer->normalize((string) BaseUri::from($current->value)->resolve($location));
                    if (str_starts_with($current->value, 'https://') && str_starts_with($next->value, 'http://')) {
                        throw new CrawlFailure('https_downgrade');
                    }
                    $redirects[] = ['url' => $current->value, 'status' => $response->status, 'location' => $next->value];
                    if ($browserType !== null) {
                        $browserPolicy->assertAllowed($next, $browserType);
                        // Chromium pokračuje novým brokerovým požadavkem; relativní URL mají správný základ.
                        return new FetchResult($original, $current->value, $response->status, ['location' => [$next->value]], $redirects, transferredBytes: $bytes, durationMs: (hrtime(true) - $start) / 1000000);
                    }
                    $current = $next;
                    continue;
                }
                $type = $response->headers['content-type'][0] ?? '';
                $contentType = strtolower(trim(explode(';', $type)[0]));
                if ($browserType !== null) {
                    if (!in_array($contentType, BrowserResourcePolicy::MIME[$browserType], true)) {
                        throw new CrawlFailure('unsupported_content_type');
                    }
                    return new FetchResult($original, $current->value, $response->status, $response->headers, [], $contentType, null, $bytes, (hrtime(true) - $start) / 1000000, $response->body);
                }
                if ($kind === 'image') {
                    if ($response->status < 400 && !str_starts_with($contentType, 'image/')) {
                        throw new CrawlFailure('unsupported_content_type');
                    }
                    return new FetchResult($original, $current->value, $response->status, [], $redirects, $contentType, null, $bytes, (hrtime(true) - $start) / 1000000);
                }
                $allowedTypes = match ($kind) {
                    'robots' => ['text/plain'],
                    'llms' => ['text/plain', 'text/markdown', 'text/x-markdown'],
                    'sitemap' => ['application/xml', 'text/xml', 'application/gzip', 'application/x-gzip', 'application/octet-stream'],
                    default => ['text/html', 'application/xhtml+xml'],
                };
                if (!in_array($contentType, $allowedTypes, true)) {
                    throw new CrawlFailure('unsupported_content_type');
                }
                $charset = preg_match('/;\s*charset\s*=\s*"?([a-zA-Z0-9_-]+)/i', $type, $match) ? $match[1] : 'UTF-8';
                $html = $kind === 'html' ? @iconv($charset, 'UTF-8', $response->body) : $response->body;
                if ($html === false) {
                    throw new CrawlFailure('unsupported_charset');
                }
                $observations = array_merge($response->observations, [
                    'dns_ipv4' => count(array_filter($addresses, static fn (string $address): bool => !str_contains($address, ':'))),
                    'dns_ipv6' => count(array_filter($addresses, static fn (string $address): bool => str_contains($address, ':'))),
                ]);
                return new FetchResult($original, $current->value, $response->status, $response->headers, $redirects, $contentType, $charset, $bytes, (hrtime(true) - $start) / 1000000, $html, observations: $observations);
            }
            throw new CrawlFailure('redirect_limit');
        } catch (InvalidArgumentException) {
            $error = 'blocked_url_or_domain';
        } catch (CrawlFailure $exception) {
            $error = $exception->reason;
        }
        return new FetchResult($original, $current->value, $response?->status, $response->headers ?? [], $redirects, $contentType, $charset, $bytes, (hrtime(true) - $start) / 1000000, errorCode: $error);
    }
}
