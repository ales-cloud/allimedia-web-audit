<?php

declare(strict_types=1);

use App\Modules\Crawling\CrawlFailure;
use App\Modules\Crawling\FetchLimits;
use App\Modules\Crawling\Network\CurlTransport;
use App\Modules\Crawling\Network\PublicIpPolicy;
use App\Modules\Crawling\Network\SystemDnsResolver;
use App\Modules\Crawling\SafePageFetcher;
use App\Modules\Crawling\ServerBudget;
use App\Modules\Security\ProtectedDomainPolicy;
use App\Modules\Security\UrlNormalizer;

require '/worker/vendor/autoload.php';
/** @var FetchLimits $limits */
$limits = require __DIR__.'/settings.php';
$normalizer = new UrlNormalizer();
$ips = new PublicIpPolicy();
$domains = new ProtectedDomainPolicy(array_values(array_filter(explode(',', getenv('PROTECTED_AUDIT_DOMAINS') ?: 'allimedia.cz'))));
$budget = new ServerBudget();
$fetcher = new SafePageFetcher($normalizer, $domains, new SystemDnsResolver($ips), $ips, new CurlTransport($limits, $ips), $limits, $budget);
$socket = '/run/crawler/worker.sock';
if (file_exists($socket)) {
    if (filetype($socket) !== 'socket') {
        throw new RuntimeException('Neočekávaný soubor na cestě privátního socketu.');
    }
    unlink($socket);
}
umask(0077);
$server = stream_socket_server('unix://'.$socket, $errno, $message);
if ($server === false) {
    throw new RuntimeException('Privátní socket nelze vytvořit.');
}
pcntl_async_signals(true);
pcntl_signal(SIGALRM, static function (): void {
    throw new CrawlFailure('job_timeout');
});
while (true) {
    $client = @stream_socket_accept($server, -1);
    if ($client === false) {
        continue;
    }
    stream_set_timeout($client, 2);
    $correlation = bin2hex(random_bytes(16));
    try {
        pcntl_alarm($limits->jobTimeoutSeconds + 2);
        $line = fgets($client, 4098);
        if ($line === false || !str_ends_with($line, "\n") || strlen($line) > 4096) {
            throw new CrawlFailure('invalid_request');
        }
        $input = json_decode($line, true, 8, JSON_THROW_ON_ERROR);
        if (!is_array($input)) {
            throw new CrawlFailure('invalid_request');
        }
        if (($input['operation'] ?? '') === 'ping') {
            $output = ['status' => 'ok'];
        } else {
            if (getenv('AUDIT_CRAWLER_ENABLED') !== 'true') {
                throw new CrawlFailure('crawler_disabled');
            }
            if (!in_array($input['operation'] ?? '', ['fetch', 'resource', 'browser_resource'], true) || !is_string($input['url'] ?? null)) {
                throw new CrawlFailure('invalid_request');
            }
            if (in_array($input['operation'], ['resource', 'browser_resource'], true)) {
                $isBrowser = $input['operation'] === 'browser_resource';
                if (!is_string($input['scope_host'] ?? null) || (!$isBrowser && !in_array($input['kind'] ?? '', ['html', 'robots', 'sitemap', 'image', 'llms'], true))) {
                    throw new CrawlFailure('invalid_request');
                }
                $browserPolicy = null;
                if ($isBrowser) {
                    if (getenv('BROWSER_RESOURCE_BROKER_ENABLED') !== 'true' || !is_string($input['kind'] ?? null) || !str_starts_with($input['kind'], 'browser_')
                        || !is_array($input['external_hosts'] ?? null)) {
                        throw new CrawlFailure('broker_disabled');
                    }
                    $browserPolicy = new \App\Modules\Crawling\BrowserResourcePolicy($input['scope_host'], $input['external_hosts']);
                    pcntl_alarm(min($limits->jobTimeoutSeconds, 5) + 2);
                }
                $permit = static function (\App\Modules\Security\NormalizedUrl $url, string $ip, int $bytes) use ($client): void {
                    $request = json_encode(['operation' => 'reserve', 'url' => $url->value, 'ip' => $ip, 'bytes' => $bytes], JSON_THROW_ON_ERROR)."\n";
                    if (@fwrite($client, $request) !== strlen($request)) {
                        throw new CrawlFailure('quota_denied');
                    }
                    $reply = fgets($client, 128);
                    if ($reply === false || (json_decode($reply, true)['allowed'] ?? false) !== true) {
                        throw new CrawlFailure('quota_denied');
                    }
                };
                $bodyLimit = $isBrowser ? \App\Modules\Crawling\BrowserResourcePolicy::bodyLimit(substr($input['kind'], 8)) : match ($input['kind']) {
                    'robots' => 512000,
                    'llms' => 131072,
                    'sitemap' => 262144,
                    'image' => 1024,
                    default => $limits->maxBodyBytes,
                };
                $resourceLimits = new FetchLimits(...array_replace(get_object_vars($limits), ['maxBodyBytes' => min($limits->maxBodyBytes, $bodyLimit), 'jobTimeoutSeconds' => min($limits->jobTimeoutSeconds, $isBrowser ? 5 : 60), 'requestTimeoutMs' => $isBrowser ? min($limits->requestTimeoutMs, 2000) : $limits->requestTimeoutMs, 'connectTimeoutMs' => $isBrowser ? min($limits->connectTimeoutMs, 1000) : $limits->connectTimeoutMs, 'maxAttempts' => $isBrowser ? 1 : $limits->maxAttempts]));
                $resourceFetcher = new SafePageFetcher($normalizer, $domains, new SystemDnsResolver($ips), $ips, new CurlTransport($resourceLimits, $ips), $resourceLimits, $budget);
                $result = $resourceFetcher->fetchResource($normalizer->normalize($input['url']), !$isBrowser && ($input['allow_protected'] ?? false) === true, $input['kind'], $isBrowser ? null : $input['scope_host'], $permit, $browserPolicy);
            } else {
                $result = $fetcher->fetch($normalizer->normalize($input['url']), ($input['allow_protected'] ?? false) === true);
            }
            $output = $result->toWire();
            if ($result->errorCode !== null) {
                error_log(json_encode(['event' => 'crawl_rejected', 'code' => $result->errorCode, 'correlation_id' => $correlation], JSON_THROW_ON_ERROR));
            }
        }
    } catch (Throwable $exception) {
        $code = $exception instanceof CrawlFailure ? $exception->reason : 'invalid_request';
        $output = ['error' => $code];
        error_log(json_encode(['event' => 'crawl_rejected', 'code' => $code, 'correlation_id' => $correlation], JSON_THROW_ON_ERROR));
    } finally {
        pcntl_alarm(0);
    }
    $payload = json_encode($output, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)."\n";
    stream_set_timeout($client, 3);
    $offset = 0;
    while ($offset < strlen($payload)) {
        $count = @fwrite($client, substr($payload, $offset, 65536));
        if ($count === false || $count === 0) {
            break;
        }
        $offset += $count;
    }
    fclose($client);
    unset($payload, $output, $input, $result);
}
