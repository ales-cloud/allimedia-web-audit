<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RequireMfa
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (!$user instanceof User || !$user->two_factor_secret || !$user->two_factor_confirmed_at || !$request->session()->get('admin.mfa_verified')
            || !hash_equals(hash('sha256', $user->id.'|'.$user->two_factor_secret), (string) $request->session()->get('admin.mfa_identity', ''))) {
            return redirect()->route('admin.security');
        }

        return $next($request);
    }
}
