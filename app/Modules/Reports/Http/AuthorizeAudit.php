<?php

declare(strict_types=1);

namespace App\Modules\Reports\Http;

use App\Modules\Audit\Audit;
use App\Modules\Reports\ReportAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class AuthorizeAudit
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next, string ...$options): Response
    {
        $audit = $request->route('audit');
        $access = app(ReportAccess::class);
        abort_unless($audit instanceof Audit && $access->canManage($audit, $request, in_array('fixture', $options, true)), 404);
        abort_if(in_array('active', $options, true) && $access->expired($audit), 410);

        return $next($request);
    }
}
