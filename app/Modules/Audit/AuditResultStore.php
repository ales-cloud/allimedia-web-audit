<?php

declare(strict_types=1);

namespace App\Modules\Audit;

use App\Modules\Audit\Data\CheckResult;
use App\Modules\Audit\Enums\CheckStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use App\Modules\Crawling\CrawlFailure;

final class AuditResultStore
{
    public function check(Audit $audit, string $pageId, CheckResult $result): void
    {
        DB::transaction(fn () => $this->checkLocked($audit, $pageId, $result));
    }

    public function supplement(Audit $audit, string $pageId, CheckResult $result): void
    {
        DB::transaction(fn () => $this->checkLocked($audit, $pageId, $result, true));
    }

    private function checkLocked(Audit $audit, string $pageId, CheckResult $result, bool $supplement = false): void
    {
        $current = Audit::whereKey($audit->id)->lockForUpdate()->firstOrFail();
        $completedSupplement = $supplement && $current->public_preview_enabled && $current->email_verified_at !== null
            && in_array($current->status, ['completed', 'partial'], true) && $current->rules_version === $result->rulesVersion
            && in_array($result->ruleId, (new PackageCatalog())->ids($current->categories), true);
        if (($supplement && !$completedSupplement) || (!$completedSupplement && in_array($current->status, AuditLifecycle::TERMINAL, true)) || $current->expires_at->isPast()
            || !DB::table('audit_pages')->where('id', $pageId)->where('audit_id', $audit->id)->exists()) {
            throw new CrawlFailure('invalid_result_owner');
        }
        $existing = DB::table('audit_checks')->where('audit_page_id', $pageId)->where('rule_key', $result->ruleId)->first();
        $id = $existing->id ?? (string) Str::uuid();
        DB::table('audit_checks')->updateOrInsert(['id' => $id], [
            'audit_id' => $audit->id, 'audit_page_id' => $pageId, 'rule_key' => $result->ruleId,
            'category' => $result->category->value, 'status' => $result->status->value, 'severity' => $result->severity->value,
            'confidence' => $result->confidence, 'evidence' => json_encode($result->evidence, JSON_THROW_ON_ERROR),
            'explanation' => $result->explanation, 'recommendation' => $result->recommendation, 'rules_version' => $result->rulesVersion,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('audit_findings')->where('audit_check_id', $id)->delete();
        if (in_array($result->status, [CheckStatus::Warning, CheckStatus::Fail], true)) {
            DB::table('audit_findings')->insert(['id' => (string) Str::uuid(), 'audit_id' => $audit->id, 'audit_check_id' => $id, 'severity' => $result->severity->value, 'description' => $result->explanation, 'created_at' => now(), 'updated_at' => now()]);
        }
    }
}
