<?php

declare(strict_types=1);

namespace App\Modules\Crawling\Network;

use App\Modules\Crawling\CrawlFailure;
use Symfony\Component\HttpFoundation\Cookie;

final class ResponseObservations
{
    public const BOOLEAN_KEYS = ['tls_verified', 'identity_requested'];
    public const INTEGER_KEYS = ['tls_not_before', 'tls_not_after', 'dns_ipv4', 'dns_ipv6', 'cookies', 'cookie_secure_missing', 'cookie_httponly_missing', 'cookie_samesite_missing', 'cookie_samesite_invalid', 'cookie_invalid'];

    /** @param list<string> $headers
     * @return array<string, int|bool>
     */
    public static function cookies(array $headers): array
    {
        $result = array_fill_keys(['cookies', 'cookie_secure_missing', 'cookie_httponly_missing', 'cookie_samesite_missing', 'cookie_samesite_invalid', 'cookie_invalid'], 0);
        foreach ($headers as $header) {
            $result['cookies']++;
            try {
                $cookie = Cookie::fromString($header);
                $result['cookie_secure_missing'] += $cookie->isSecure() ? 0 : 1;
                $result['cookie_httponly_missing'] += $cookie->isHttpOnly() ? 0 : 1;
                $result['cookie_samesite_missing'] += $cookie->getSameSite() === null ? 1 : 0;
                $result['cookie_samesite_invalid'] += $cookie->getSameSite() === 'none' && !$cookie->isSecure() ? 1 : 0;
            } catch (\Throwable) {
                $result['cookie_invalid']++;
            }
        }
        return $result;
    }

    /** @return array<string, int|bool> */
    public static function validate(mixed $data): array
    {
        if (!is_array($data) || count($data) > count(self::BOOLEAN_KEYS) + count(self::INTEGER_KEYS)) {
            throw new CrawlFailure('invalid_worker_response');
        }
        foreach ($data as $key => $value) {
            if (in_array($key, self::BOOLEAN_KEYS, true) && is_bool($value)) {
                continue;
            }
            if (in_array($key, self::INTEGER_KEYS, true) && is_int($value) && $value >= 0 && $value <= 10000000000) {
                continue;
            }
            throw new CrawlFailure('invalid_worker_response');
        }
        return $data;
    }
}
