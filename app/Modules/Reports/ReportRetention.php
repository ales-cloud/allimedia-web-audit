<?php

declare(strict_types=1);

namespace App\Modules\Reports;

use App\Modules\Audit\Audit;
use App\Modules\Audit\AuditQuota;
use App\Modules\Leads\Lead;
use App\Modules\Reports\AI\TechnicalBundle;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class ReportRetention
{
    public function __construct(private AuditQuota $quota, private PrivateArtifacts $artifacts)
    {
    }

    public function expire(Audit $audit): void
    {
        if ($audit->expires_at->isPast()) {
            app(\App\Modules\Browser\BrowserTasks::class)->stopAudit($audit->id, 'expired');
        }
        DB::transaction(function () use ($audit): void {
            $current = Audit::whereKey($audit->id)->lockForUpdate()->first();
            if ($current === null || $current->status === 'expired' || $current->expires_at->isFuture()) {
                return;
            }
            // Smazání browser relace nebo stránky by přes cizí klíče smazalo i evidenci snímku.
            DB::table('audit_assets')->where('audit_id', $current->id)->update(['browser_session_id' => null]);
            DB::table('browser_sessions')->where('audit_id', $current->id)->delete();
            DB::table('ai_analyses')->where('audit_id', $current->id)->update(['audit_id' => null]);
            $leads = Lead::where('audit_id', $current->id);
            DB::table('contact_messages')->whereIn('lead_id', (clone $leads)->select('id'))->delete();
            $leads->update(['report_status' => 'expired', 'verification_token_hash' => null, 'verification_expires_at' => null, 'pending_marketing_consent' => false, 'pending_consent_version' => null, 'pending_consent_text' => null]);
            foreach (['report_review_events', 'report_reviews', 'report_access_grants', 'audit_pages', 'audit_discovered_urls', 'audit_events', 'audit_jobs', 'audit_scores', 'audit_checks', 'audit_findings'] as $table) {
                DB::table($table)->where('audit_id', $current->id)->delete();
            }
            $this->quota->release($current);
            $current->update(['status' => 'expired', 'host' => '[odstraněno]', 'registered_domain' => null,
                'scope' => [], 'categories' => [], 'initial_packages' => [], 'normalized_url' => '', 'robots_policy' => null, 'ai_robots_policy' => null, 'llms_analysis' => null,
                'report_token' => null, 'error_code' => null, 'pages_processed' => 0, 'pages_discovered' => 0,
                'requests_reserved' => 0, 'bytes_reserved' => 0]);
        });
        DB::afterCommit(fn () => $this->cleanupAssets($audit->id));
    }

    private function cleanupAssets(?string $auditId = null): void
    {
        $assets = DB::table('audit_assets')->join('audits', 'audits.id', '=', 'audit_assets.audit_id')
            ->where('audits.status', 'expired')->select('audit_assets.id', 'audit_assets.audit_id', 'audit_assets.private_key');
        if ($auditId !== null) {
            $assets->where('audit_assets.audit_id', $auditId);
        }
        foreach ($assets->lazyById(100, 'audit_assets.id', 'id') as $asset) {
            if ($this->artifacts->delete($asset->audit_id, $asset->private_key)) {
                DB::table('audit_assets')->where('id', $asset->id)->delete();
            }
        }
    }

    public function prune(): void
    {
        $this->cleanupAssets();
        app(TechnicalBundle::class)->prune();
        foreach (DB::table('ai_analyses')->where('retention_until', '<=', now())->where('status', 'reserved')->limit(100)->pluck('id') as $id) {
            app(\App\Modules\Integrations\AI\BudgetLedger::class)->fail($id, true);
        }
        DB::table('ai_analyses')->where('retention_until', '<=', now())->whereIn('status', ['completed', 'rejected', 'released'])->delete();
        DB::table('report_access_grants')->where('expires_at', '<=', now())->delete();
        DB::table('contact_messages')->where('expires_at', '<=', now())->delete();
        DB::table('privacy_requests')->where('expires_at', '<=', now())->delete();
        Lead::whereNotNull('verification_expires_at')->where('verification_expires_at', '<=', now())
            ->update(['verification_token_hash' => null, 'verification_expires_at' => null, 'pending_marketing_consent' => false, 'pending_consent_version' => null, 'pending_consent_text' => null]);
        $ids = Lead::where('retention_until', '<=', now())->limit(500)->pluck('id');
        DB::transaction(function () use ($ids): void {
            $leads = Lead::whereIn('id', $ids)->where('retention_until', '<=', now())->lockForUpdate()->get();
            app(\App\Modules\Integrations\Leads\LeadJournal::class)->forget($leads->modelKeys());
            Lead::whereIn('id', $leads->pluck('id'))->delete();
        });
        Audit::where('status', 'expired')->where('expires_at', '<', now()->subDays(30))
            ->whereNotExists(fn (Builder $query) => $query->from('audit_assets')->whereColumn('audit_id', 'audits.id'))
            ->whereNotExists(fn (Builder $query) => $query->from('browser_tasks')->whereColumn('audit_id', 'audits.id')
                ->whereNot('status', 'completed')->whereNotNull('fence')->whereNull('artifacts_cleaned_at'))
            ->whereNotExists(fn (Builder $query) => $query->from('pdf_reports')->whereColumn('audit_id', 'audits.id')
                ->whereNot('status', 'completed')->whereNotNull('fence')->whereNull('artifacts_cleaned_at'))
            ->limit(100)->get()->each->delete();
    }
}
