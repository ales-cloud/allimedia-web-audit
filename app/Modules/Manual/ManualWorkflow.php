<?php

declare(strict_types=1);

namespace App\Modules\Manual;

use App\Models\User;
use App\Modules\Audit\Audit;
use App\Modules\Audit\AuditLifecycle;
use App\Modules\Reports\Scoring\ScoreSnapshots;
use App\Modules\Reports\Pdf\PdfReport;
use App\Modules\Reports\Pdf\PdfTasks;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class ManualWorkflow
{
    public function authorize(ManualRequest $request, User $owner): ManualSource
    {
        abort_unless($owner->role === 'owner' && $owner->two_factor_secret !== null && $owner->two_factor_confirmed_at !== null, 403);
        $source = ManualSource::whereKey($request->source_id)->where('user_id', $owner->id)->firstOrFail();
        abort_unless(app(ManualRegistry::class)->fresh($source), 503, 'Registr výmazů vyžaduje obnovu.');
        abort_if($request->retention_until->isPast(), 410);
        return $source;
    }

    public function start(ManualRequest $request, User $owner): Audit
    {
        $this->authorize($request, $owner);
        abort_unless(app()->environment(['local', 'testing']) && config('manual.mode') === 'manual' && config('manual.live_enabled'), 503, 'Ruční živé audity jsou vypnuté.');
        $created = null;
        try {
            return DB::transaction(function () use ($request, $owner, &$created): Audit {
                $source = ManualSource::whereKey($request->source_id)->lockForUpdate()->firstOrFail();
                $request = ManualRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
                $this->authorize($request, $owner);
                abort_unless(app(ManualRegistry::class)->fresh($source), 503);
                abort_if($request->audit_id !== null, 409, 'Tato žádost již má přiřazený audit.');
                app(ManualApproval::class)->assertCurrent($request, $owner);
                $audit = app(AuditLifecycle::class)->create($owner, 'https://'.$request->domain.'/', $request->packages);
                $created = $audit;
                $audit->update(['public_preview_enabled' => false]);
                $request->update(['audit_id' => $audit->id]);
                app(ManualApproval::class)->event($request, 'queued');
                abort_unless(app(ManualRegistry::class)->fresh($source), 503);
                return $audit;
            });
        } catch (\Throwable $error) {
            if ($created instanceof Audit && !Audit::whereKey($created->id)->exists()) {
                app(\App\Modules\Audit\AuditQuota::class)->release($created);
            }
            throw $error;
        }
    }

    public function review(ManualRequest $request, User $owner, string $summary, string $limitations = ''): void
    {
        $this->authorize($request, $owner);
        abort_if(strlen($summary) > 20000 || strlen($limitations) > 4000, 422);
        DB::transaction(function () use ($request, $owner, $summary, $limitations): void {
            ManualSource::whereKey($request->source_id)->lockForUpdate()->firstOrFail();
            $request = ManualRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
            $this->authorize($request, $owner);
            $audit = $this->audit($request, $owner);
            $audit = Audit::whereKey($audit->id)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($audit->status, ['completed', 'partial'], true), 409, 'Audit není dokončený.');
            $quality = app(ManualQuality::class)->inspect($audit);
            abort_if($quality['issues'] !== [] && mb_strlen(trim($limitations)) < 20, 422, 'Vysvětlete neprovedené nebo chybějící části reportu před schválením k předání.');
            $request->update(['client_summary' => $summary, 'limitations_note' => $limitations, 'reviewed_at' => now()]);
            $request->update(['review_hash' => app(ManualQuality::class)->hash($audit)]);
            app(ManualApproval::class)->event($request, 'reviewed');
        });
    }

    public function audit(ManualRequest $request, User $owner): Audit
    {
        $audit = Audit::whereKey($request->audit_id)->where('user_id', $owner->id)->firstOrFail();
        abort_if($audit->expires_at->isPast() || $audit->status === 'expired', 410);
        abort_unless($audit->host === $request->domain && array_diff($audit->categories, $request->packages) === [] && !$audit->public_preview_enabled, 409);
        return $audit;
    }

    /** @return array<string, mixed> */
    public function manifest(ManualRequest $request, User $owner, ?string $pdfId): array
    {
        $this->authorize($request, $owner);
        return DB::transaction(function () use ($request, $owner, $pdfId): array {
            ManualSource::whereKey($request->source_id)->lockForUpdate()->firstOrFail();
            $current = ManualRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
            Audit::whereKey($current->audit_id)->lockForUpdate()->firstOrFail();
            return $this->lockedManifest($current, $owner, $pdfId);
        });
    }

    /** @return array<string, mixed> */
    private function lockedManifest(ManualRequest $request, User $owner, ?string $pdfId): array
    {
        $source = $this->authorize($request, $owner);
        $audit = $this->audit($request, $owner);
        abort_unless($request->reviewed_at !== null && in_array($audit->status, ['completed', 'partial'], true) && $audit->completed_at !== null, 409, 'Nejprve zkontrolujte skutečné výsledky.');
        $snapshots = app(ScoreSnapshots::class)->forAudit($audit);
        abort_unless(hash_equals((string) $request->review_hash, app(ManualQuality::class)->hash($audit)), 409, 'Podklady se od schválení změnily. Zkontrolujte report znovu.');
        $scores = [];
        foreach (DB::table('audit_scores')->where('audit_id', $audit->id)->whereIn('category', $audit->categories)->get() as $score) {
            $scores[$score->category] = ['value' => $score->value === null ? null : (float) $score->value, 'version' => $score->score_version];
        }
        $hash = null;
        abort_if($pdfId === null && mb_strlen(trim($request->limitations_note ?? '')) < 20, 422, 'Před exportem vysvětlete nedostupnost PDF nebo vyberte dokončený soubor.');
        $expires = min($request->retention_until, $audit->expires_at, now()->addDays(14));
        if ($pdfId !== null) {
            $pdf = PdfReport::whereKey($pdfId)->where('audit_id', $audit->id)->where('status', 'completed')->firstOrFail();
            $review = \App\Modules\Reports\ReportReview::where('audit_id', $audit->id)->first();
            abort_unless($pdf->variant === 'client' && ($review === null || app(\App\Modules\Reports\ReportReviews::class)->approved($audit, $review)), 409, 'Klientské PDF vyžaduje aktuální odborné schválení.');
            $expected = $audit->categories;
            sort($expected);
            abort_unless($pdf->packages === $expected, 409, 'PDF musí odpovídat provedeným oblastem.');
            abort_unless(hash_equals(app(PdfTasks::class)->selectionHash($audit, $expected), $pdf->selection_hash), 409, 'PDF neobsahuje aktuální klientské shrnutí. Vygenerujte nové PDF.');
            $asset = DB::table('audit_assets')->where('id', $pdf->asset_id)->where('audit_id', $audit->id)->where('type', 'pdf')->where('mime', 'application/pdf')->where('expires_at', '>', now())->first();
            abort_unless($asset !== null && hash_equals(app(PdfTasks::class)->key($pdf), $asset->private_key), 404);
            $path = Storage::disk('local')->path($asset->private_key);
            abort_unless(is_file($path) && !is_link($path) && realpath(dirname($path)) === realpath(Storage::disk('local')->path('')).'/audits/'.$audit->id && filesize($path) <= 8388608, 404);
            $hash = hash_file('sha256', $path);
            $expires = min($expires, \Carbon\CarbonImmutable::parse($asset->expires_at));
        }
        $payload = ['schema' => 'allimedia.manual.results.2', 'source_id' => $source->id, 'request_id' => $request->request_id, 'audit_id' => $audit->id,
            'domain' => $audit->host, 'packages' => $audit->categories, 'completed_at' => $audit->completed_at->toIso8601String(), 'status' => $audit->status, 'scores' => $scores,
            'severe_count' => DB::table('audit_checks')->where('audit_id', $audit->id)->whereIn('status', ['fail', 'warning'])->whereIn('severity', ['critical', 'high'])->count(),
            'methodology' => $audit->fresh()->score_version, 'pdf_sha256' => $hash, 'expires_at' => $expires->toIso8601String(), 'acknowledged_erasures' => array_slice(array_keys(app(ManualRegistry::class)->read()[$source->id]['deleted']), 0, 500),
            'coverage' => array_map(static fn (array $score): ?float => isset($score['coverage']) ? (float) $score['coverage'] : null, $snapshots),
            'pdf_status' => $hash === null ? 'unavailable' : 'completed', 'report_sha256' => $request->review_hash,
            'owner_approval' => ['status' => 'approved', 'reviewed_at' => $request->reviewed_at->toIso8601String()]];
        abort_unless(app(ManualRegistry::class)->fresh($source), 503);
        return app(SignedTransfer::class)->sign($payload);
    }
}
