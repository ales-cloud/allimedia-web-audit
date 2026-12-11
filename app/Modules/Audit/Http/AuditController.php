<?php

declare(strict_types=1);

namespace App\Modules\Audit\Http;

use App\Modules\Audit\Audit;
use App\Modules\Audit\AuditLifecycle;
use App\Modules\Crawling\CrawlFailure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class AuditController
{
    public function store(Request $request, AuditLifecycle $lifecycle): RedirectResponse
    {
        $data = $request->validate(['url' => ['required', 'string', 'max:2048'], 'categories' => ['required', 'array', 'min:1', 'max:2'], 'categories.*' => ['in:technical,seo']]);
        try {
            $audit = $lifecycle->create($request->user(), $data['url'], $data['categories']);
        } catch (\InvalidArgumentException|CrawlFailure $exception) {
            return back()->withInput($request->only(['url', 'categories']))->withErrors(['url' => $exception instanceof CrawlFailure ? \App\Modules\Reports\ReportVocabulary::reason($exception->reason) : 'Adresa není v povoleném rozsahu.']);
        }
        return redirect()->route('report.show', $audit->report_token);
    }

    public function cancel(Audit $audit, AuditLifecycle $lifecycle): RedirectResponse
    {
        $lifecycle->finish($audit, 'cancelled');
        return redirect()->route('report.show', $audit->report_token);
    }
}
