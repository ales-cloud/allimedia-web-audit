<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Leads;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

final class AuthenticateIntegration
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(config('leads_integration.enabled') && config('leads_integration.legal_approved'), 503);
        abort_unless($request->isSecure(), 403);
        abort_if(strlen($request->getContent()) > 4096 || strlen($request->getRequestUri()) > 4096, 413);
        $id = (string) $request->header('X-Allimedia-Identity');
        $nonce = (string) $request->header('X-Allimedia-Nonce');
        $time = (string) $request->header('X-Allimedia-Time');
        $signature = (string) $request->header('X-Allimedia-Signature');
        abort_unless(\Illuminate\Support\Str::isUuid($id) && preg_match('/^[a-f0-9]{32}$/D', $nonce)
            && preg_match('/^[0-9]{10}$/D', $time) && preg_match('/^[a-f0-9]{64}$/D', $signature), 401);
        $identity = IntegrationIdentity::find($id);
        abort_if($identity === null || $identity->revoked_at !== null || $identity->expires_at->isPast(), 401);
        abort_if(abs(time() - (int) $time) > config('leads_integration.clock_skew_seconds'), 401);
        $canonical = implode("\n", [$request->method(), $request->getRequestUri(), $time, $nonce, hash('sha256', $request->getContent())]);
        abort_unless(hash_equals(hash_hmac('sha256', $canonical, $identity->secret), $signature), 401);
        abort_unless(Cache::store('redis')->add('leads:nonce:'.$id.':'.$nonce, true, 300), 409);
        $key = 'leads:rate:'.$id;
        /** @var \Illuminate\Cache\RedisStore $store */
        $store = Cache::store('redis')->getStore();
        $lock = $store->lock($key.':lock', 5);
        abort_unless($lock->get(), 429);
        try {
            abort_if(RateLimiter::tooManyAttempts($key, (int) config('leads_integration.requests_per_minute')), 429);
            RateLimiter::hit($key, 60);
        } finally {
            $lock->release();
        }
        $request->attributes->set('lead_identity', $identity);
        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        return $response;
    }
}
