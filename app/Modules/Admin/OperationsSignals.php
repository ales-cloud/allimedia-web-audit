<?php

declare(strict_types=1);

namespace App\Modules\Admin;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

final class OperationsSignals
{
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        try {
            $names = ['requests'];
            $status = $response->getStatusCode();
            if ($status === 429) {
                $names[] = 'quota_rejections';
            }
            if ($status >= 500) {
                $names[] = 'server_errors';
            }
            if ($request->is('api/integrations/leads/*') && $status >= 400) {
                $names[] = 'integration_errors';
            }
            if ($request->is('overeni/*') && $status >= 400) {
                $names[] = 'verification_rejections';
            }
            foreach ($names as $name) {
                $key = 'operations:'.gmdate('YmdH').':'.$name;
                Cache::store('redis')->add($key, 0, 7200);
                Cache::store('redis')->increment($key);
            }
        } catch (\Throwable) {
            // Výpadek telemetrie nesmí změnit odpověď ani zalogovat požadavek.
        }
    }
}
