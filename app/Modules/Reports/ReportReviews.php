<?php

declare(strict_types=1);

namespace App\Modules\Reports;

use App\Modules\Audit\Audit;
use Illuminate\Support\Facades\DB;

final class ReportReviews
{
    public function digest(Audit $audit, ?ReportReview $review): string
    {
        return hash('sha256', json_encode([app(ReportSnapshot::class)->hash($audit), $review?->summary, $review?->decisions,
            config('audit_transparency.version'), config('pdf_reports.version')], JSON_THROW_ON_ERROR));
    }

    public function approved(Audit $audit, ?ReportReview $review): bool
    {
        return $review?->approved_at !== null && hash_equals((string) $review->approved_hash, $this->digest($audit, $review));
    }

    /** @param array<string, mixed> $input */
    public function save(Audit $audit, array $input): void
    {
        DB::transaction(function () use ($audit, $input): void {
            $current = Audit::whereKey($audit->id)->lockForUpdate()->firstOrFail();
            abort_if($current->expires_at->isPast(), 410);
            abort_unless(in_array($current->status, ['completed', 'partial'], true), 409);
            $snapshot = app(ReportSnapshot::class)->hash($current);
            abort_unless(hash_equals($snapshot, $input['snapshot_hash']), 409, 'Podklady se změnily. Obnovte kontrolu reportu.');
            $review = ReportReview::firstOrNew(['audit_id' => $current->id]);
            $review->snapshot_hash = $snapshot;
            $decisions = $review->decisions ?? [];
            if (!empty($input['check_id'])) {
                abort_unless(DB::table('audit_checks')->where('audit_id', $current->id)->where('id', $input['check_id'])->exists(), 422);
                abort_if(in_array($input['decision'], ['exclude', 'manual'], true) && mb_strlen(trim($input['reason'] ?? '')) < 10, 422, 'Uveďte konkrétní důvod rozhodnutí.');
                $decisions[$input['check_id']] = ['state' => $input['decision'], 'reason' => app(AI\ExportRedactor::class)->text($input['reason'] ?? ''),
                    'note' => app(AI\ExportRedactor::class)->text($input['note'] ?? '')];
            }
            $review->decisions = $decisions;
            if (array_key_exists('summary', $input)) {
                $review->summary = app(AI\ExportRedactor::class)->text($input['summary'] ?? '');
            }
            $review->approved_at = null;
            $review->approved_hash = null;
            if (($input['action'] ?? '') === 'approve') {
                abort_if(mb_strlen(trim($review->summary ?? '')) < 30, 422, 'Před schválením doplňte odborné shrnutí a jeho omezení.');
                $review->approved_at = \Carbon\CarbonImmutable::now();
                $review->approved_hash = $this->digest($current, $review);
            }
            $review->save();
            DB::table('report_review_events')->insert(['audit_id' => $current->id,
                'payload' => \Illuminate\Support\Facades\Crypt::encryptString(json_encode(['summary' => $review->summary,
                    'decisions' => $review->decisions, 'snapshot_hash' => $snapshot, 'approved_hash' => $review->approved_hash], JSON_THROW_ON_ERROR)), 'created_at' => now()]);
            DB::table('admin_audit_logs')->insert(['user_id' => $current->user_id, 'action' => 'report.review.'.(($input['action'] ?? '') === 'approve' ? 'approved' : 'saved'),
                'correlation_id' => (string) \Illuminate\Support\Str::uuid(), 'created_at' => now()]);
        });
    }
}
