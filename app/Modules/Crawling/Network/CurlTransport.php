<?php

declare(strict_types=1);

namespace App\Modules\Crawling\Network;

use App\Modules\Crawling\Contracts\HttpTransport;
use App\Modules\Crawling\CrawlFailure;
use App\Modules\Crawling\Data\HttpResponse;
use App\Modules\Crawling\FetchLimits;
use App\Modules\Security\NormalizedUrl;

final class CurlTransport implements HttpTransport
{
    public function __construct(private FetchLimits $limits, private PublicIpPolicy $policy)
    {
    }

    public function request(NormalizedUrl $url, string $ip, int $timeoutMs, string $method = 'GET'): HttpResponse
    {
        $this->policy->assertAllowed($ip);
        if (!in_array($method, ['GET', 'HEAD'], true)) {
            throw new CrawlFailure('blocked_method');
        }
        $headers = new ResponseHeaders($this->limits, $method === 'HEAD');
        $body = '';
        $failure = null;
        $port = str_starts_with($url->value, 'https://') ? 443 : 80;
        $address = str_contains($ip, ':') ? '['.$ip.']' : $ip;
        $curl = curl_init($url->value);
        curl_setopt_array($curl, [
            CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*', CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_RESOLVE => [$url->host.':'.$port.':'.$address],
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CERTINFO => true,
            CURLOPT_CONNECTTIMEOUT_MS => min($timeoutMs, $this->limits->connectTimeoutMs),
            CURLOPT_TIMEOUT_MS => min($timeoutMs, $this->limits->requestTimeoutMs),
            CURLOPT_NOSIGNAL => true, CURLOPT_NOBODY => $method === 'HEAD',
            CURLOPT_USERAGENT => $this->limits->userAgent.'/1.0 (+https://allimedia.cz)',
            CURLOPT_HTTPHEADER => ['Accept: text/html, application/xhtml+xml', 'Accept-Encoding: identity'],
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use ($headers, &$failure): int {
                try {
                    $headers->accept($line);
                    return strlen($line);
                } catch (CrawlFailure $exception) {
                    $failure = $exception->reason;
                    return 0;
                }
            },
            CURLOPT_WRITEFUNCTION => function ($handle, string $chunk) use (&$body, &$failure): int {
                if (strlen($body) + strlen($chunk) > $this->limits->maxBodyBytes) {
                    $failure = 'response_too_large';
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        try {
            $success = curl_exec($curl);
            $errno = curl_errno($curl);
            $peer = (string) curl_getinfo($curl, CURLINFO_PRIMARY_IP);
            $duration = (float) curl_getinfo($curl, CURLINFO_TOTAL_TIME) * 1000;
            if ($failure !== null) {
                throw new CrawlFailure($failure);
            }
            if ($success === false) {
                throw new CrawlFailure(match ($errno) {
                    CURLE_OPERATION_TIMEDOUT => 'timeout',
                    CURLE_SSL_CACERT, CURLE_SSL_CONNECT_ERROR => 'tls_failed',
                    CURLE_WEIRD_SERVER_REPLY => 'invalid_headers',
                    default => 'connection_failed',
                });
            }
            if (inet_pton($peer) !== inet_pton($ip)) {
                throw new CrawlFailure('peer_mismatch');
            }
            $this->policy->assertAllowed($peer);
            if ($headers->status < 200) {
                throw new CrawlFailure('invalid_headers');
            }
            $observations = ResponseObservations::cookies($headers->values['set-cookie'] ?? []);
            $observations['identity_requested'] = true;
            if ($port === 443) {
                $observations['tls_verified'] = true;
                $certificates = curl_getinfo($curl, CURLINFO_CERTINFO);
                $certificate = isset($certificates[0]['Cert']) ? openssl_x509_parse($certificates[0]['Cert']) : false;
                if (is_array($certificate) && isset($certificate['validFrom_time_t'], $certificate['validTo_time_t'])) {
                    $observations['tls_not_before'] = (int) $certificate['validFrom_time_t'];
                    $observations['tls_not_after'] = (int) $certificate['validTo_time_t'];
                }
            }
            unset($headers->values['set-cookie']);

            return new HttpResponse($headers->status, $headers->values, $body, strlen($body) + $headers->bytes, $duration, $peer, $observations);
        } finally {
            curl_close($curl);
        }
    }
}
