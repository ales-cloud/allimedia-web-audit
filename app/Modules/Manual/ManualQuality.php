<?php

declare(strict_types=1);

namespace App\Modules\Manual;

use App\Modules\Audit\Audit;
use App\Modules\Browser\BrowserReport;
use App\Modules\Reports\ReportDataBuilder;
use Illuminate\Support\Facades\DB;

final class ManualQuality
{
    /** @return array<string, mixed> */
    public function inspect(Audit $audit): array
    {
        $report = app(ReportDataBuilder::class)->full($audit);
        $sessions = app(BrowserReport::class)->sessions($audit);
        $counts = $report->checks->countBy('status')->all();
        $issues = [];
        if ($report->pages->isEmpty() || $report->checks->isEmpty()) {
            $issues[] = 'Chybí analyzované stránky nebo auditní nálezy.';
        }
        if ($audit->status === 'partial') {
            $issues[] = 'HTTP audit byl dokončený pouze částečně.';
        }
        if (($counts['unavailable'] ?? 0) + ($counts['error'] ?? 0) > 0) {
            $issues[] = 'Část kontrol je neprovedená nebo má chybu měření.';
        }
        if (in_array('technical', $audit->categories, true) && ($sessions === [] || DB::table('audit_assets')->where('audit_id', $audit->id)->whereNotNull('browser_session_id')->where('render_state', '!=', 'complete')->exists())) {
            $issues[] = 'Browserové podklady chybí nebo vykreslení není kompletní.';
        }
        return ['report' => $report, 'counts' => $counts, 'issues' => $issues, 'sessions' => $sessions,
            'assets' => app(BrowserReport::class)->assets($audit), 'hash' => $this->hash($audit)];
    }

    public function hash(Audit $audit): string
    {
        // Hash váže kontrolu na uložený obsah, nikoli na čas otevření nebo náhodné šifrování shrnutí.
        $item = ManualRequest::where('audit_id', $audit->id)->first();
        return hash('sha256', json_encode([$audit->id, $audit->status, $audit->completed_at, $audit->categories,
            DB::table('audit_checks')->where('audit_id', $audit->id)->orderBy('id')->get(['id', 'rule_key', 'status', 'severity', 'confidence', 'evidence', 'explanation', 'recommendation', 'rules_version']),
            DB::table('audit_pages')->where('audit_id', $audit->id)->orderBy('id')->get(['id', 'http_status', 'analysis']),
            DB::table('audit_scores')->where('audit_id', $audit->id)->orderBy('category')->get(['category', 'source_hash', 'breakdown']),
            DB::table('audit_assets')->where('audit_id', $audit->id)->whereNotNull('browser_session_id')->orderBy('id')->get(['id', 'size', 'render_state']),
            $item?->client_summary, $item?->limitations_note], JSON_THROW_ON_ERROR));
    }
}
