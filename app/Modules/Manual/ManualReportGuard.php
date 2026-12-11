<?php

declare(strict_types=1);

namespace App\Modules\Manual;

use App\Modules\Audit\Audit;
use App\Modules\Reports\ReportToken;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Čtecí ochrana ručních výsledků po obnově; žádné automatické mazání v HTTP. */
final class ManualReportGuard
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $audit = $request->route('audit');
        if (!$audit instanceof Audit && $request->is('report/*')) {
            $token = $request->route('token');
            if (is_string($token) && preg_match('/^[a-f0-9]{64}$/D', $token)) {
                $audit = Audit::where('public_token_hash', ReportToken::hash($token))->first();
            }
        }
        if ($audit instanceof Audit) {
            $item = ManualRequest::where('audit_id', $audit->id)->first();
            if ($item !== null) {
                $source = ManualSource::findOrFail($item->source_id);
                if ($request->user() !== null) {
                    abort_unless((int) $source->user_id === $request->user()->id, 404);
                }
                abort_unless(app(ManualRegistry::class)->fresh($source), 503, 'Registr výmazů vyžaduje obnovu.');
                abort_if($item->retention_until->isPast(), 410);
            }
        }
        return $next($request);
    }
}
