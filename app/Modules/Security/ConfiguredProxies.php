<?php

declare(strict_types=1);

namespace App\Modules\Security;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class ConfiguredProxies
{
    public function handle(Request $request, Closure $next): Response
    {
        $proxies = config('production.trusted_proxies', []);
        foreach ($proxies as $proxy) {
            $parts = explode('/', $proxy);
            $ip = filter_var($parts[0], FILTER_VALIDATE_IP);
            if ($ip === false || count($parts) > 2 || (isset($parts[1]) && (!ctype_digit($parts[1]) || (int) $parts[1] < 1 || (int) $parts[1] > (str_contains($ip, ':') ? 128 : 32)))) {
                throw new \RuntimeException('trusted_proxy_invalid');
            }
        }
        Request::setTrustedProxies($proxies, Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO | Request::HEADER_X_FORWARDED_PORT);
        return $next($request);
    }
}
