<?php

declare(strict_types=1);

namespace App\Modules\Reports\Http;

use App\Modules\Audit\Audit;
use App\Modules\Reports\ReportDataBuilder;
use App\Modules\Reports\ReportQuality;
use App\Modules\Reports\ReportReview;
use App\Modules\Reports\ReportReviews;
use App\Modules\Reports\ReportSnapshot;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class ReportReviewController
{
    public function show(Audit $audit, Request $request): \Illuminate\Contracts\View\View
    {
        $report = app(ReportDataBuilder::class)->full($audit);
        $quality = app(ReportQuality::class)->build($audit, $report);
        $review = ReportReview::where('audit_id', $audit->id)->first();
        $tab = in_array($request->query('tab'), ['problems', 'good', 'unverified', 'all', 'evidence'], true) ? $request->query('tab') : 'overview';
        $rows = $report->checks->filter(static function ($row) use ($request, $tab): bool {
            $states = match ($tab) {
                'problems' => ['fail', 'warning'], 'good' => ['pass'], 'unverified' => ['unavailable', 'error'], default => []
            };
            return ($states === [] || in_array($row->status, $states, true))
                && (!$request->filled('area') || in_array($row->rule_key, app(\App\Modules\Audit\PackageCatalog::class)->ids([(string) $request->query('area')])))
                && (!$request->filled('severity') || $row->severity === $request->query('severity'))
                && (!$request->filled('rule') || str_contains($row->rule_key, mb_substr((string) $request->query('rule'), 0, 100)));
        })->values();
        $page = max(1, (int) $request->query('page', 1));
        $results = new \Illuminate\Pagination\LengthAwarePaginator(
            $rows->forPage($page, 20)->values(),
            $rows->count(),
            20,
            $page,
            ['path' => $request->url(), 'query' => $request->query()]
        );
        return view('admin.report-review', ['audit' => $audit, 'report' => $report, 'quality' => $quality, 'review' => $review,
            'tab' => $tab, 'results' => $results, 'snapshot' => app(ReportSnapshot::class)->hash($audit), 'approved' => app(ReportReviews::class)->approved($audit, $review)]);
    }

    public function store(Audit $audit, Request $request): \Illuminate\Http\RedirectResponse
    {
        $input = $request->validate(['snapshot_hash' => ['required', 'regex:/^[a-f0-9]{64}$/D'], 'summary' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'check_id' => ['nullable', 'uuid'], 'decision' => ['required_with:check_id', Rule::in(['include', 'exclude', 'manual'])],
            'reason' => ['nullable', 'string', 'max:1000'], 'note' => ['nullable', 'string', 'max:2000'], 'action' => ['required', Rule::in(['save', 'approve'])]]);
        app(ReportReviews::class)->save($audit, $input);
        return back()->with('status', 'Recenzní rozhodnutí bylo uloženo. Původní měření a skóre se nezměnila.');
    }
}
