<?php

declare(strict_types=1);

namespace App\Modules\Browser;

use App\Modules\Audit\Audit;
use App\Modules\Audit\AuditLifecycle;
use App\Modules\Audit\AuditQuota;
use App\Modules\Crawling\BrowserResourcePolicy;
use App\Modules\Crawling\CrawlFailure;
use App\Modules\Crawling\Data\FetchResult;
use App\Modules\Crawling\Discovery\RobotsPolicy;
use App\Modules\Crawling\Runtime\UnixRpcClient;
use App\Modules\Security\UrlNormalizer;
use App\Modules\Security\UrlSafetyPolicy;

final class BrowserResourceBroker
{
    private int $requests = 0;
    private int $bytes = 0;
    private int $redirects = 0;
    private int $reservedBytes = 0;
    /** @var array<string, array<string, mixed>> */
    private array $robots = [];

    /** @param list<string> $externalHosts */
    public function __construct(private Audit $audit, private array $externalHosts = [], private ?\Closure $guard = null)
    {
        new BrowserResourcePolicy($audit->host, $externalHosts);
    }

    /** @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function fetch(array $request): array
    {
        try {
            ($this->guard ?? static fn () => null)();
            if ((!app()->environment('testing') && (!config('browser_audit.live_enabled') || $this->audit->public_preview_enabled)) || !config('crawler.enabled') || !config('audit_pipeline.enabled')) {
                throw new CrawlFailure('broker_disabled');
            }
            $this->reserveRequest();
            if (!is_string($request['url'] ?? null) || strlen($request['url']) > 2048
                || !is_string($request['type'] ?? null) || ($request['method'] ?? null) !== 'GET') {
                throw new CrawlFailure('resource_request_denied');
            }
            $url = (new UrlNormalizer())->normalize($request['url']);
            $policy = new BrowserResourcePolicy($this->audit->host, $this->externalHosts);
            $policy->assertAllowed($url, $request['type']);
            $current = $this->audit->fresh();
            if ($current === null || $current->expires_at->isPast() || in_array($current->status, AuditLifecycle::TERMINAL, true)) {
                throw new CrawlFailure('audit_inactive');
            }
            $robots = $this->robots($url->host, str_starts_with($url->value, 'https://') ? 'https' : 'http');
            if (!(new RobotsPolicy())->decide($robots, $url->value)['allowed']) {
                throw new CrawlFailure('robots_disallow');
            }
            $type = $request['type'];
            $result = FetchResult::fromWire((new UnixRpcClient(config('crawler.socket'), 9))->call([
                'operation' => 'browser_resource', 'url' => $url->value, 'kind' => 'browser_'.$type,
                'scope_host' => $this->audit->host, 'external_hosts' => $this->externalHosts,
            ], function (array $permit) use ($policy, $type): void {
                ($this->guard ?? static fn () => null)();
                $target = (new UrlNormalizer())->normalize($permit['url']);
                $policy->assertAllowed($target, $type);
                if (!(new RobotsPolicy())->decide($this->robots($target->host, str_starts_with($target->value, 'https://') ? 'https' : 'http'), $target->value)['allowed']) {
                    throw new CrawlFailure('robots_disallow');
                }
                $this->reserveBytes($permit['bytes']);
                app(AuditQuota::class)->reserveBrowser($this->audit, $target, $type, $permit['ip'], $permit['bytes'], $this->externalHosts);
            }));
            if ($result->errorCode !== null) {
                throw new CrawlFailure($result->errorCode);
            }
            if (($this->bytes += $result->transferredBytes) > 4194304 || (($this->redirects += count($result->redirects)) > 10)) {
                throw new CrawlFailure('resource_budget');
            }
            if ($result->redirects !== [] && $type !== 'document') {
                // CSS/JS mají relativní odkazy; bez zachování finální báze je nelze věrně přehrát.
                if ($type !== 'font' && ($type !== 'image' || str_ends_with(strtolower(parse_url($url->value, PHP_URL_PATH)), '.svg'))) {
                    throw new CrawlFailure('resource_redirect_unsupported');
                }
                $next = $this->fetch(['url' => $result->redirects[0]['location'], 'type' => $type, 'method' => 'GET']);
                if (isset($next['http_bytes'])) {
                    $next['http_bytes'] += $result->transferredBytes;
                }
                return $next;
            }
            $headers = [];
            foreach (['content-type', 'location', 'content-security-policy', 'x-content-type-options', 'access-control-allow-origin', 'cross-origin-resource-policy', 'referrer-policy'] as $name) {
                if (isset($result->headers[$name])) {
                    $headers[$name] = implode(', ', $result->headers[$name]);
                }
            }
            return ['status' => $result->httpStatus, 'headers' => $headers, 'body_base64' => base64_encode($result->html),
                'http_bytes' => $result->transferredBytes, 'body_bytes' => strlen($result->html), 'duration_ms' => $result->durationMs];
        } catch (\Throwable $exception) {
            return ['error' => $exception instanceof CrawlFailure ? $exception->reason : 'resource_failed'];
        }
    }

    /** @return array<string, mixed> */
    private function robots(string $host, string $scheme): array
    {
        if (isset($this->robots[$host])) {
            return $this->robots[$host];
        }
        if ($host === $this->audit->host) {
            if (!is_array($this->audit->robots_policy) || !in_array($this->audit->robots_state, ['available', 'unavailable'], true)) {
                throw new CrawlFailure('robots_unreachable');
            }
            return $this->robots[$host] = $this->audit->robots_policy;
        }
        // Externí host má vlastní robots; jeho allowlist nikdy nepovoluje HTML discovery.
        $this->reserveRequest();
        $result = FetchResult::fromWire((new UnixRpcClient(config('crawler.socket'), 9))->call([
            'operation' => 'resource', 'url' => $scheme.'://'.$host.'/robots.txt', 'kind' => 'robots', 'scope_host' => $host, 'allow_protected' => false,
        ], function (array $permit) use ($host): void {
            ($this->guard ?? static fn () => null)();
            $url = (new UrlNormalizer())->normalize($permit['url']);
            (new UrlSafetyPolicy())->assertAllowed($url, $host, 'robots');
            if (parse_url($url->value, PHP_URL_PATH) !== '/robots.txt') {
                throw new CrawlFailure('unsafe_resource_url');
            }
            $this->reserveBytes($permit['bytes']);
            app(AuditQuota::class)->reserveBrowser($this->audit, $url, 'robots', $permit['ip'], $permit['bytes'], $this->externalHosts);
        }));
        if ($result->errorCode !== null) {
            throw new CrawlFailure('robots_unreachable');
        }
        return $this->robots[$host] = (new RobotsPolicy())->parse($result, config('audit_pipeline.user_agent'));
    }

    private function reserveBytes(int $bytes): void
    {
        // Horní meze zahrnují také neúspěšné a nedokončené přenosy, nikoli jen hotová těla.
        if ($bytes < 1024 || $this->reservedBytes + $bytes > 4194304) {
            throw new CrawlFailure('resource_budget');
        }
        $this->reservedBytes += $bytes;
    }

    private function reserveRequest(): void
    {
        if (++$this->requests > 40) {
            throw new CrawlFailure('resource_request_denied');
        }
    }
}
