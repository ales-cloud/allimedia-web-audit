<?php

declare(strict_types=1);

namespace App\Modules\Security;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class ProductionGuard
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('production.enforce')) {
            $host = parse_url((string) config('app.url'), PHP_URL_HOST);
            abort_unless($request->isSecure() && $request->getHost() === $host && !config('app.debug')
                && config('session.secure') && config('session.http_only') && config('session.encrypt')
                && config('session.same_site') === 'strict' && config('session.driver') === 'redis'
                && config('cache.default') === 'redis' && config('queue.default') === 'redis'
                && is_string(config('database.redis.default.password')) && strlen(config('database.redis.default.password')) >= 32, 503);
        }
        if ($request->is('admin/leads', 'report/*', 'overeni/*')) {
            abort_unless(app(\App\Modules\Integrations\Leads\ErasureLedger::class)->allowsAccess(), 503);
        }
        return $next($request);
    }
}
