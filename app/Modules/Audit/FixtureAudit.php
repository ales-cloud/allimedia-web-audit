<?php

declare(strict_types=1);

namespace App\Modules\Audit;

use App\Jobs\FixtureAuditStep;
use App\Modules\Audit\Data\PageSnapshot;
use App\Modules\Checks\Shared\HtmlFacts;
use App\Modules\Reports\ReportToken;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class FixtureAudit
{
    public static function enabled(): bool
    {
        return app()->environment(['local', 'testing']) && config('public_reports.fixtures_enabled');
    }

    /** @param list<string> $categories */
    public function create(array $categories, string $fingerprint): Audit
    {
        abort_unless(self::enabled(), 404);
        abort_if($categories === [] || count($categories) > 2 || count(array_unique($categories)) !== count($categories)
            || array_diff($categories, app(CategoryRegistry::class)->available()) !== [], 422);
        return DB::transaction(function () use ($categories, $fingerprint): Audit {
            $token = ReportToken::generate();
            $id = (string) Str::uuid();
            DB::table('audits')->insertOrIgnore(['id' => $id, 'public_token_hash' => ReportToken::hash($token),
                'report_token' => Crypt::encryptString($token), 'host' => 'ukazka.example.com', 'normalized_url' => Crypt::encryptString('https://ukazka.example.com/'),
                'status' => 'queued', 'mode' => 'fixture', 'stage' => 'fixture_pages', 'public_preview_enabled' => true,
                'request_fingerprint' => $fingerprint, 'categories' => json_encode($categories, JSON_THROW_ON_ERROR), 'initial_packages' => json_encode($categories, JSON_THROW_ON_ERROR),
                'scope' => json_encode(['hostname' => 'ukazka.example.com', 'max_pages' => 2, 'max_depth' => 1, 'fixture_run' => config('public_reports.fixture_run_id')], JSON_THROW_ON_ERROR),
                'rules_version' => config('audit_pipeline.rules_version'), 'score_version' => 'not_implemented',
                'expires_at' => now()->addHours(48), 'started_at' => now(), 'heartbeat_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            $audit = Audit::where('request_fingerprint', $fingerprint)->firstOrFail();
            if ($audit->id === $id) {
                app(AuditLifecycle::class)->event($audit, 'queued');
                FixtureAuditStep::dispatch($id)->afterCommit();
            }
            return $audit;
        });
    }

    public function step(string $id): bool
    {
        if (!self::enabled()) {
            return false;
        }
        return DB::transaction(function () use ($id): bool {
            $audit = Audit::whereKey($id)->lockForUpdate()->first();
            if ($audit === null || $audit->mode !== 'fixture' || !$audit->public_preview_enabled || $audit->expires_at->isPast() || in_array($audit->status, AuditLifecycle::TERMINAL, true)) {
                return false;
            }
            $index = DB::table('audit_pages')->where('audit_id', $id)->count();
            if ($index >= 2) {
                app(AuditLifecycle::class)->finish($audit, 'completed');
                return false;
            }
            $audit->update(['status' => 'running', 'heartbeat_at' => now()]);
            $url = 'https://ukazka.example.com/'.($index === 0 ? '' : 'kontakt');
            $html = \Illuminate\Support\Facades\File::get(resource_path('fixtures/'.($index === 0 ? 'home' : 'contact').'.html'));
            $snapshot = new PageSnapshot($url, 200, [], $html, robotsState: 'not_checked', sitemapState: 'not_checked');
            $facts = (new HtmlFacts())->get($snapshot);
            $pageId = (string) Str::uuid();
            DB::table('audit_pages')->insert(['id' => $pageId, 'audit_id' => $id, 'url' => Crypt::encryptString($url),
                'url_hash' => hash('sha256', $url), 'final_url_hash' => hash('sha256', $url), 'status' => 'completed', 'source' => 'fixture',
                'http_status' => 200, 'depth' => $index, 'content_hash' => hash('sha256', $html),
                'analysis' => Crypt::encryptString(json_encode($facts, JSON_THROW_ON_ERROR)), 'fetched_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            foreach ((new PackageCatalog())->rules($audit->categories) as $rule) {
                app(AuditResultStore::class)->check($audit, $pageId, $rule->evaluate($snapshot));
            }
            $audit->update(['pages_processed' => $index + 1, 'pages_discovered' => 2, 'stage' => $index === 1 ? 'finalizing' : 'fixture_pages']);
            return true;
        });
    }

    public function fail(string $id): void
    {
        DB::transaction(function () use ($id): void {
            $audit = Audit::whereKey($id)->lockForUpdate()->first();
            if ($audit === null || $audit->mode !== 'fixture' || !$audit->public_preview_enabled) {
                return;
            }
            $status = $audit->pages_processed > 0 ? 'partial' : 'failed';
            app(AuditLifecycle::class)->finish($audit, $status, 'fixture_processing_failed');
        });
    }
}
