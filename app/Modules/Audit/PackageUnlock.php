<?php

declare(strict_types=1);

namespace App\Modules\Audit;

use App\Modules\Audit\Data\PageSnapshot;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class PackageUnlock
{
    public function unlock(Audit $candidate): void
    {
        DB::transaction(function () use ($candidate): void {
            $audit = Audit::whereKey($candidate->id)->lockForUpdate()->firstOrFail();
            if (!$audit->public_preview_enabled || $audit->email_verified_at === null || $audit->expires_at->isPast()
                || !in_array($audit->status, ['completed', 'partial'], true) || $audit->rules_version !== config('audit_pipeline.rules_version')) {
                return;
            }
            $packages = app(CategoryRegistry::class)->available();
            if (array_diff($packages, $audit->categories) === []) {
                return;
            }
            $audit->update(['categories' => $packages]);
            foreach (DB::table('audit_pages')->where('audit_id', $audit->id)->get() as $page) {
                $facts = $page->analysis === null ? null : AuditRelationships::facts($page->analysis);
                // Bez uloženého snímku nic nedostahujeme ani nenahrazujeme prázdným HTML.
                $snapshot = new PageSnapshot($facts['final_url'] ?? Crypt::decryptString($page->url), $page->http_status ?? 0, [], '', robotsState: $audit->robots_state, sitemapState: $audit->sitemap_state, facts: $facts ?? []);
                $existing = DB::table('audit_checks')->where('audit_page_id', $page->id)->pluck('rule_key')->all();
                foreach ((new PackageCatalog())->rules($packages) as $rule) {
                    if (!in_array($rule->id(), $existing, true)) {
                        $missing = $facts === null || (in_array($rule->id(), ['technical.redirect', 'technical.redirect_chain'], true) && !is_int($facts['redirect_count'] ?? null));
                        $result = $missing ? new \App\Modules\Audit\Data\CheckResult(
                            $rule->id(),
                            $rule->category(),
                            \App\Modules\Audit\Enums\CheckStatus::Unavailable,
                            \App\Modules\Audit\Enums\Severity::Informational,
                            $snapshot->url,
                            null,
                            ['reason' => 'not_observed'],
                            'Podklad nebyl bezpečně uložen. Kontrola nebyla provedena.',
                            null,
                            $audit->rules_version,
                            $rule->name
                        ) : $rule->evaluate($snapshot);
                        app(AuditResultStore::class)->supplement($audit, $page->id, $result);
                    }
                }
            }
        });
    }
}
