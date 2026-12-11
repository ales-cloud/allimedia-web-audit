<?php

declare(strict_types=1);

namespace App\Modules\Crawling;

use App\Modules\Security\NormalizedUrl;
use App\Modules\Security\ProtectedDomainPolicy;
use App\Modules\Security\UrlNormalizer;
use App\Modules\Security\UrlSafetyPolicy;
use League\Uri\Uri;

final readonly class BrowserResourcePolicy
{
    public const MIME = [
        'document' => ['text/html', 'application/xhtml+xml'],
        'stylesheet' => ['text/css'],
        'script' => ['text/javascript', 'application/javascript', 'application/x-javascript'],
        'image' => ['image/png', 'image/jpeg', 'image/webp', 'image/gif', 'image/avif', 'image/x-icon', 'image/vnd.microsoft.icon', 'image/svg+xml'],
        'font' => ['font/woff', 'font/woff2', 'font/ttf', 'font/otf', 'application/font-woff', 'application/x-font-ttf', 'application/vnd.ms-fontobject'],
    ];

    /** @param array<array-key, mixed> $externalHosts */
    public function __construct(public string $originHost, public array $externalHosts = [])
    {
        if (count($externalHosts) > 8 || !array_is_list($externalHosts)) {
            throw new CrawlFailure('invalid_resource_policy');
        }
        foreach ([$originHost, ...$externalHosts] as $host) {
            if (!is_string($host) || (new UrlNormalizer())->normalize('https://'.$host.'/')->host !== $host) {
                throw new CrawlFailure('invalid_resource_policy');
            }
            (new ProtectedDomainPolicy(['allimedia.cz']))->assertPublicAllowed((new UrlNormalizer())->normalize('https://'.$host.'/'));
        }
    }

    public function assertAllowed(NormalizedUrl $url, string $type): void
    {
        (new ProtectedDomainPolicy(['allimedia.cz']))->assertPublicAllowed($url);
        if (!isset(self::MIME[$type]) || !in_array($url->host, [$this->originHost, ...$this->externalHosts], true)
            || ($type === 'document' && $url->host !== $this->originHost)) {
            throw new CrawlFailure('resource_out_of_scope');
        }
        $uri = Uri::new($url->value);
        $query = $uri->getQuery();
        if ($query !== null) {
            parse_str($query, $parameters);
            if ($type === 'document' || count($parameters) !== 1 || !in_array(array_key_first($parameters), ['v', 'ver', 'version'], true)
                || str_contains($query, '&') || str_contains($query, ';') || str_contains($query, '%')
                || !is_string(reset($parameters)) || !preg_match('/^[a-zA-Z0-9._-]{1,40}$/D', reset($parameters))) {
                throw new CrawlFailure('unsafe_resource_url');
            }
        }
        $path = $uri->getPath();
        $plain = (new UrlNormalizer())->normalize((string) $uri->withQuery(null));
        // Stávající politika kontroluje akční cesty, dekódování a délku; přípona se posuzuje zvlášť.
        $suffix = match ($type) {
            'stylesheet' => '~\.css$~iD', 'script' => '~\.(?:js|mjs)$~iD',
            'image' => '~\.(?:png|jpe?g|webp|gif|avif|ico|svg)$~iD',
            'font' => '~\.(?:woff2?|ttf|otf|eot)$~iD', default => null,
        };
        if ($suffix === null) {
            (new UrlSafetyPolicy())->assertAllowed($plain, $url->host);
        } else {
            if (!preg_match($suffix, $path)) {
                throw new CrawlFailure('unsafe_resource_url');
            }
            $withoutSuffix = preg_replace('~\.[a-zA-Z0-9]+$~D', '', (string) $plain->value);
            if ($withoutSuffix === null) {
                throw new CrawlFailure('unsafe_resource_url');
            }
            (new UrlSafetyPolicy())->assertAllowed((new UrlNormalizer())->normalize($withoutSuffix), $url->host);
        }
    }

    public static function bodyLimit(string $type): int
    {
        return match ($type) {
            'stylesheet' => 65536, 'script' => 131072, 'image', 'font' => 262144, default => 524288,
        };
    }

    public function assertRobots(NormalizedUrl $url): void
    {
        (new ProtectedDomainPolicy(['allimedia.cz']))->assertPublicAllowed($url);
        if (!in_array($url->host, [$this->originHost, ...$this->externalHosts], true) || Uri::new($url->value)->getPath() !== '/robots.txt') {
            throw new CrawlFailure('resource_out_of_scope');
        }
        (new UrlSafetyPolicy())->assertAllowed($url, $url->host, 'robots');
    }
}
