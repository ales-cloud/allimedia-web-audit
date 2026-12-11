<?php

declare(strict_types=1);

namespace App\Modules\Reports\Http;

use App\Modules\Audit\Audit;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use App\Modules\Reports\ReportAccess;
use App\Modules\Reports\ReportDataBuilder;
use App\Modules\Reports\ReportVocabulary;
use App\Modules\Leads\LocalMailPolicy;
use Illuminate\Http\JsonResponse;

final class ReportController
{
    public function __invoke(string $token, Request $request, ReportAccess $access): View|\Illuminate\Http\Response
    {
        $audit = ReportAudience::audit($request);
        if ($access->expired($audit)) {
            return response()->view('reports.expired', [], 410);
        }
        if (!$audit->public_preview_enabled || $access->full($audit, $request)) {
            return $this->fullView($audit, $token, $access->canManage($audit, $request, allowFixture: true));
        }
        return view('reports.preview', ['report' => app(ReportDataBuilder::class)->preview($audit), 'token' => $token,
            'labels' => ReportVocabulary::STATES, 'mailAvailable' => app(LocalMailPolicy::class)->allowed()]);
    }

    public function admin(Audit $audit, ReportAccess $access): View|\Illuminate\Http\Response
    {
        if ($access->expired($audit)) {
            return response()->view('reports.expired', [], 410);
        }
        return $this->fullView($audit, $audit->report_token, true);
    }

    private function fullView(Audit $audit, string $token, bool $administrator): View
    {
        $report = app(ReportDataBuilder::class)->full($audit);
        $visible = $report->checks->filter(static function ($row) use ($audit): bool {
            $category = request()->query('category');
            return (!is_string($category) || !in_array($category, $audit->categories, true) || in_array($row->rule_key, app(\App\Modules\Audit\PackageCatalog::class)->ids([$category])))
                && (!request()->filled('status') || request()->query('status') === 'all' || $row->status === request()->query('status'))
                && (!request()->filled('severity') || request()->query('severity') === 'all' || $row->severity === request()->query('severity'))
                && (!request()->filled('rule') || str_contains($row->rule_key, mb_substr((string) request()->query('rule'), 0, 100)));
        })->values();
        $page = max(1, (int) request()->query('page', 1));
        $pagination = new \Illuminate\Pagination\LengthAwarePaginator(
            $visible->forPage($page, 30)->values(),
            $visible->count(),
            30,
            $page,
            ['path' => request()->url(), 'query' => request()->query()]
        );
        return view('reports.show', ['audit' => $report->summary, 'checks' => $report->checks, 'names' => $report->names,
            'visibleChecks' => collect($pagination->items()), 'pagination' => $pagination,
            'pages' => $report->pages, 'technologies' => $report->technologies, 'labels' => ReportVocabulary::STATES,
            'token' => $token, 'auditId' => $audit->id, 'administrator' => $administrator,
            'scores' => $report->scores, 'repairPlan' => $report->repairPlan, 'entityGraph' => $report->entityGraph,
            'browserSessions' => app(\App\Modules\Browser\BrowserReport::class)->sessions($audit),
            'browserState' => app(\App\Modules\Browser\BrowserReport::class)->state($audit),
            'browserAssets' => $administrator && app(ReportAccess::class)->owns($audit, request()->user()) ? app(\App\Modules\Browser\BrowserReport::class)->assets($audit) : []]);
    }

    public function status(string $token, Request $request, ReportAccess $access): JsonResponse
    {
        $audit = ReportAudience::audit($request);
        if ($access->expired($audit)) {
            return response()->json(['status' => 'expired', 'label' => 'Platnost reportu vypršela.'], 410);
        }
        $processing = $audit->status === 'running' && in_array($audit->stage, ['finalizing', 'images'], true);
        return response()->json(['status' => $audit->status, 'label' => $processing ? 'Zpracovávání výsledků' : ReportVocabulary::STATES[$audit->status],
            'pages_processed' => $audit->pages_processed, 'pages_discovered' => $audit->pages_discovered,
            'fixture' => $audit->mode === 'fixture', 'terminal' => in_array($audit->status, \App\Modules\Audit\AuditLifecycle::TERMINAL, true)]);
    }
}
