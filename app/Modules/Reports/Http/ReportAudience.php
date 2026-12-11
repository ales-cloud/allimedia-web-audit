<?php

declare(strict_types=1);

namespace App\Modules\Reports\Http;

use App\Modules\Admin\Http\Middleware\RequireMfa;
use App\Modules\Admin\Http\Middleware\RequireOwner;
use App\Modules\Audit\Audit;
use App\Modules\Reports\ReportAccess;
use App\Modules\Reports\ReportToken;
use Closure;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;
use Symfony\Component\HttpFoundation\Response;

final class ReportAudience
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $token = (string) $request->route('token');
        abort_unless(preg_match('/^[0-9a-f]{64}$/D', $token), 404);
        $audit = Audit::where('public_token_hash', ReportToken::hash($token))->firstOrFail();
        $request->attributes->set('report_audit', $audit);
        if (!$audit->public_preview_enabled) {
            if ($request->user() !== null && !app(ReportAccess::class)->owns($audit, $request->user())) {
                abort(404);
            }
            return app(Pipeline::class)->send($request)->through([Authenticate::class, RequireOwner::class, RequireMfa::class])->then(static function (Request $request) use ($audit, $next): Response {
                abort_unless(app(ReportAccess::class)->canManage($audit, $request), 404);

                return $next($request);
            });
        }
        return $next($request);
    }

    public static function audit(Request $request): Audit
    {
        $audit = $request->attributes->get('report_audit');
        assert($audit instanceof Audit);
        return $audit;
    }
}
