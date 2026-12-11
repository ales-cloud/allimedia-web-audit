<?php

declare(strict_types=1);

namespace App\Modules\Reports;

use App\Modules\Audit\Audit;
use App\Modules\Audit\AuditRelationships;
use App\Modules\Checks\Shared\RuleCatalog;
use App\Modules\Reports\Data\FullReportData;
use App\Modules\Reports\Data\PreviewReportData;
use App\Modules\Reports\Data\ReportSummary;
use App\Modules\Security\UrlSafetyPolicy;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class ReportDataBuilder
{
    /** @return array<string, string> */
    private function names(): array
    {
        $names = [];
        foreach ((new RuleCatalog())->all() as $rule) {
            $names[$rule->id()] = $rule->name;
        }
        $names['links.known_broken'] = 'Ověřené interní chybové URL';
        return $names;
    }

    public function preview(Audit $audit): PreviewReportData
    {
        $audit = clone $audit;
        $audit->categories = $audit->initial_packages ?? array_slice($audit->categories, 0, 2);
        $query = DB::table('audit_checks')->where('audit_id', $audit->id)->whereIn('rule_key', (new \App\Modules\Audit\PackageCatalog())->ids($audit->categories));
        $counts = (clone $query)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status')->map(static fn ($count): int => (int) $count)->all();
        $names = $this->names();
        $findings = (clone $query)->whereIn('status', ['fail', 'warning'])->orderBy('status')->orderBy('rule_key')
            ->select(['rule_key', 'status', 'explanation', 'recommendation'])->limit(30)->get()->unique('rule_key')->take(3)
            ->map(static fn ($row): array => ['name' => $names[$row->rule_key] ?? 'Auditní kontrola', 'status' => $row->status, 'explanation' => $row->explanation, 'recommendation' => $row->recommendation])->values()->all();
        $success = (clone $query)->where('status', 'pass')->orderBy('rule_key')->first(['rule_key']);
        if ($success !== null) {
            $findings = [...array_slice($findings, 0, 2), ['name' => $names[$success->rule_key] ?? 'Auditní kontrola', 'status' => 'pass',
                'explanation' => 'Kontrola byla v části analyzovaného vzorku v pořádku. Nejde o potvrzení bezchybnosti celého webu.', 'recommendation' => null]];
        }
        return new PreviewReportData(ReportSummary::from($audit), $counts, $findings);
    }

    public function full(Audit $audit): FullReportData
    {
        $checks = DB::table('audit_checks')->where('audit_id', $audit->id)->whereIn('rule_key', (new \App\Modules\Audit\PackageCatalog())->ids($audit->categories))->orderBy('audit_page_id')->orderBy('rule_key')->get();
        $pages = DB::table('audit_pages')->where('audit_id', $audit->id)->orderBy('created_at')->orderBy('id')->get();
        $storedEvidence = app(StoredEvidence::class)->forChecks($checks, $pages);
        $technologies = [];
        foreach ($pages as $i => $page) {
            if (in_array('technical', $audit->categories, true)) {
                foreach (AuditRelationships::facts($page->analysis)['technologies'] ?? [] as $technology) {
                    $technology['page'] = $i + 1;
                    $technologies[] = $technology;
                }
            }
            $page->display_url = app(UrlSafetyPolicy::class)->display(Crypt::decryptString($page->url));
            unset($page->analysis, $page->url, $page->canonical);
        }
        $names = $this->names();
        foreach ($checks as $check) {
            $check->presentation = app(ResultPresenter::class)->present($check, $names[$check->rule_key] ?? 'Auditní kontrola', $audit->mode, $pages->firstWhere('id', $check->audit_page_id)?->display_url, app(VerificationCatalog::class)->publicTarget($audit->host, $audit->mode), $storedEvidence[$check->id] ?? []);
        }
        $checks = $checks->sortBy(fn ($check): int => app(ResultPresenter::class)->priority($check))->values();
        return new FullReportData(
            ReportSummary::from($audit),
            $checks,
            $pages,
            $names,
            $technologies,
            array_intersect_key(app(\App\Modules\Reports\Scoring\ScoreSnapshots::class)->forAudit($audit), array_flip($audit->categories)),
            app(\App\Modules\Reports\Scoring\RepairPlan::class)->build($checks, $pages),
            app(EntityGraph::class)->forAudit($audit)
        );
    }
}
