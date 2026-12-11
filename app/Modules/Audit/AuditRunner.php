<?php

declare(strict_types=1);

namespace App\Modules\Audit;

use App\Modules\Audit\Data\CheckResult;
use App\Modules\Audit\Data\PageSnapshot;
use App\Modules\Audit\Enums\CheckStatus;
use App\Modules\Audit\Enums\Severity;
use App\Modules\Checks\Shared\HtmlFacts;
use App\Modules\Checks\Shared\RuleCatalog;
use App\Modules\Checks\Shared\Hreflang;
use App\Modules\Crawling\CrawlFailure;
use App\Modules\Crawling\Data\FetchResult;
use App\Modules\Crawling\Discovery\RobotsPolicy;
use App\Modules\Crawling\Discovery\SitemapParser;
use App\Modules\Crawling\Discovery\UrlDiscovery;
use App\Modules\Crawling\Network\PublicIpPolicy;
use App\Modules\Crawling\ResourceFetcher;
use App\Modules\Security\UrlNormalizer;
use App\Modules\Security\UrlSafetyPolicy;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AuditRunner
{
    public function __construct(private ResourceFetcher $fetcher, private AuditLifecycle $lifecycle, private AuditQuota $quota, private RobotsPolicy $robots, private SitemapParser $sitemaps, private UrlDiscovery $discovery, private UrlSafetyPolicy $safety, private AuditResultStore $results, private RuleCatalog $rules, private AuditRelationships $relationships)
    {
    }

    public function step(string $id): bool
    {
        $store = Cache::store('redis')->getStore();
        assert($store instanceof \Illuminate\Cache\RedisStore);
        $lock = $store->lock('audit-step:'.$id, 100);
        if (!$lock->get()) {
            return false;
        }
        try {
            $audit = Audit::find($id);
            if ($audit === null || $audit->mode !== 'internal' || in_array($audit->status, AuditLifecycle::TERMINAL, true) || $audit->expires_at->isPast()) {
                return false;
            }
            if (!app(\App\Modules\Manual\ManualRegistry::class)->allowsAudit($audit)) {
                $this->lifecycle->finish($audit, 'cancelled', 'manual_erasure_guard');
                return false;
            }
            if (!config('crawler.enabled') || !config('audit_pipeline.enabled')) {
                $this->lifecycle->finish($audit, 'failed', 'crawler_disabled');
                return false;
            }
            if ($audit->stage === 'browser') {
                app(\App\Modules\Browser\BrowserTasks::class)->finalize($audit->id);
                return false;
            }
            if ($audit->started_at === null || $audit->started_at->addSeconds(config('audit_pipeline.max_seconds'))->isPast()) {
                $this->lifecycle->finish($audit, $audit->pages_processed > 0 ? 'partial' : 'failed', 'audit_timeout');
                return false;
            }
            $active = DB::transaction(function () use ($audit): bool {
                Audit::whereKey($audit->id)->lockForUpdate()->firstOrFail();
                $audit->refresh();
                if (in_array($audit->status, AuditLifecycle::TERMINAL, true) || $audit->expires_at->isPast()) {
                    return false;
                }
                if ($audit->status !== 'running') {
                    $this->lifecycle->event($audit, 'running');
                }
                $audit->update(['status' => 'running', 'heartbeat_at' => now()]);
                return true;
            });
            if (!$active) {
                return false;
            }
            $jobId = (string) Str::uuid();
            try {
                DB::transaction(function () use ($audit, $jobId, $id): void {
                    $this->assertActiveForWrite($audit);
                    DB::table('audit_jobs')->insert(['id' => $jobId, 'audit_id' => $id, 'type' => $audit->stage, 'status' => 'running', 'attempts' => 1, 'started_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
                });
                $continue = match ($audit->stage) {
                    'robots' => $this->robotsStep($audit),
                    'sitemap' => $this->sitemapStep($audit),
                    'llms' => $this->llmsStep($audit),
                    'images' => $this->imageStep($audit),
                    default => $this->pageStep($audit),
                };
                DB::table('audit_jobs')->where('id', $jobId)->update(['status' => 'completed', 'finished_at' => now(), 'updated_at' => now()]);
                return $continue;
            } catch (\Throwable $exception) {
                $code = $exception instanceof CrawlFailure ? $exception->reason : 'processing_error';
                DB::table('audit_jobs')->where('id', $jobId)->update(['status' => 'failed', 'error_code' => $code, 'finished_at' => now(), 'updated_at' => now()]);
                if ($code === 'worker_unavailable' && DB::table('audit_jobs')->where('audit_id', $id)->where('error_code', $code)->count() < 3) {
                    return true;
                }
                DB::transaction(function () use ($audit, $code): void {
                    Audit::whereKey($audit->id)->lockForUpdate()->firstOrFail();
                    $audit->refresh();
                    if (in_array($audit->status, AuditLifecycle::TERMINAL, true) || $audit->expires_at->isPast()) {
                        return;
                    }
                    if ($audit->pages_processed > 0) {
                        $this->knownBrokenLinks($audit);
                        $this->relationships->evaluate($audit);
                    }
                    $this->lifecycle->finish($audit, $audit->pages_processed > 0 ? 'partial' : 'failed', $code);
                });
                return false;
            }
        } finally {
            $lock->release();
        }
    }

    private function fetch(Audit $audit, string $url, string $kind): FetchResult
    {
        $target = (new UrlNormalizer())->normalize($url);
        $this->safety->assertAllowed($target, $audit->host, $kind);
        $result = $this->fetcher->fetch($target, $kind, $audit->host, function (array $message) use ($audit, $kind): void {
            DB::transaction(function () use ($audit, $kind, $message): void {
                $this->assertActiveForWrite($audit);
                if (!is_string($message['url'] ?? null) || !is_string($message['ip'] ?? null) || !is_int($message['bytes'] ?? null) || $message['bytes'] < 1024 || $message['bytes'] > 2129920) {
                    throw new CrawlFailure('invalid_quota_request');
                }
                $url = (new UrlNormalizer())->normalize($message['url']);
                $this->safety->assertAllowed($url, $audit->host, $kind);
                (new PublicIpPolicy())->assertAllowed($message['ip']);
                if ($kind !== 'robots' && !$this->robots->decide($audit->robots_policy ?? [], $url->value)['allowed']) {
                    throw new CrawlFailure('robots_disallow');
                }
                $budget = $this->quota->reserve($audit, $url->host, $message['ip'], $message['bytes']);
                $audit->update(['requests_reserved' => $budget['requests'], 'bytes_reserved' => $budget['bytes'], 'heartbeat_at' => now()]);
            });
        });
        $audit->refresh();
        if (in_array($audit->status, AuditLifecycle::TERMINAL, true)) {
            throw new CrawlFailure('audit_cancelled');
        }
        return $result;
    }

    private function robotsStep(Audit $audit): bool
    {
        $base = (new UrlNormalizer())->normalize($audit->normalized_url);
        $origin = parse_url($base->value, PHP_URL_SCHEME).'://'.$base->host;
        $response = $this->fetch($audit, $origin.'/robots.txt', 'robots');
        $policy = $this->robots->parse($response, config('audit_pipeline.user_agent'));
        if ($policy['state'] === 'unreachable' && $response->errorCode !== null) {
            throw new CrawlFailure($response->errorCode);
        }
        $aiPolicies = (new \App\Modules\Checks\AEO\AiRobotsAnalysis())->extract($response);
        return DB::transaction(function () use ($audit, $policy, $aiPolicies, $base, $origin): bool {
            $this->assertActiveForWrite($audit);
            $audit->update(['robots_policy' => $policy, 'ai_robots_policy' => $aiPolicies, 'robots_state' => $policy['state']]);
            if (!in_array($policy['state'], ['available', 'unavailable'], true)) {
                $this->lifecycle->finish($audit, 'failed', 'robots_'.$policy['state']);
                return false;
            }
            $audit->update(['stage' => 'sitemap']);
            $this->discovery->add($audit, $base->value, $base->value, 'start', 0);
            foreach (array_unique([$origin.'/sitemap.xml', ...$policy['sitemaps']]) as $url) {
                $this->discovery->add($audit, $url, $base->value, 'robots', 0, 'sitemap');
            }
            return true;
        });
    }

    private function sitemapStep(Audit $audit): bool
    {
        $query = DB::table('audit_discovered_urls')->where('audit_id', $audit->id)->where('kind', 'sitemap');
        $row = (clone $query)->whereIn('status', ['pending', 'running'])->orderBy('depth')->orderBy('id')->first();
        if ($row === null || (clone $query)->whereIn('status', ['completed', 'failed'])->count() >= config('audit_pipeline.max_sitemaps')) {
            return DB::transaction(function () use ($audit, $query): bool {
                $this->assertActiveForWrite($audit);
                (clone $query)->whereIn('status', ['pending', 'running'])->update(['status' => 'skipped', 'reason' => 'sitemap_limit']);
                $audit->update(['stage' => 'llms', 'sitemap_state' => $audit->sitemap_state ?? 'unavailable']);
                return true;
            });
        }
        $url = Crypt::decryptString($row->url);
        $this->updateDiscovery($audit, $row->id, ['status' => 'running', 'updated_at' => now()]);
        $result = $this->fetch($audit, $url, 'sitemap');
        $state = 'invalid';
        $map = null;
        try {
            if ($result->errorCode !== null || $result->httpStatus >= 400) {
                throw new CrawlFailure($result->errorCode ?? 'http_error');
            }
            $map = $this->sitemaps->parse($result->html, str_ends_with(parse_url($result->finalUrl, PHP_URL_PATH), '.gz'));
            $state = 'available';
        } catch (CrawlFailure $exception) {
            $state = $result->httpStatus === 404 ? 'unavailable' : 'invalid';
            if ($result->errorCode === 'quota_denied') {
                throw new CrawlFailure('audit_budget');
            }
        }
        DB::transaction(function () use ($audit, $row, $state, $map, $result): void {
            $this->assertActiveForWrite($audit);
            if ($state === 'available') {
                foreach ($map['urls'] as $reference) {
                    $alternates = [];
                    foreach ($map['alternates'][$reference] ?? [] as $a) {
                        $alternates[] = (new Hreflang())->reference($a['language'], $a['href'], $reference);
                    }
                    $this->discovery->add($audit, $reference, $result->finalUrl, $map['kind'] === 'sitemapindex' ? 'sitemap_index' : 'sitemap', $map['kind'] === 'sitemapindex' ? $row->depth + 1 : 1, $map['kind'] === 'sitemapindex' ? 'sitemap' : 'html', $alternates);
                    foreach ($alternates as $a) {
                        if ($a['url'] !== null && $a['valid_code']) {
                            $this->discovery->add($audit, $a['url'], $reference, 'hreflang', 1);
                        }
                    }
                }
            }
            DB::table('audit_discovered_urls')->where('id', $row->id)->update(['status' => $state === 'available' ? 'completed' : 'failed', 'reason' => $state, 'updated_at' => now()]);
            $audit->update(['sitemap_state' => $audit->sitemap_state === 'available' ? 'available' : $state]);
        });
        return true;
    }

    private function llmsStep(Audit $audit): bool
    {
        $analysis = null;
        if (in_array('aeo', $audit->categories, true)) {
            $base = (new UrlNormalizer())->normalize($audit->normalized_url);
            $url = parse_url($base->value, PHP_URL_SCHEME).'://'.$base->host.'/llms.txt';
            if ($this->robots->decide($audit->robots_policy ?? [], $url)['allowed']) {
                $analysis = (new \App\Modules\Checks\AEO\LlmsAnalysis())->extract($this->fetch($audit, $url, 'llms'));
            }
        }
        return DB::transaction(function () use ($audit, $analysis): bool {
            $this->assertActiveForWrite($audit);
            $audit->update(['llms_analysis' => $analysis, 'stage' => 'pages']);
            return true;
        });
    }

    private function pageStep(Audit $audit): bool
    {
        $query = DB::table('audit_discovered_urls')->where('audit_id', $audit->id)->where('kind', 'html');
        $row = (clone $query)->whereIn('status', ['pending', 'running'])->orderBy('priority')->orderBy('depth')->orderBy('id')->first();
        if ($row === null || $audit->pages_processed >= $audit->scope['max_pages']) {
            return DB::transaction(function () use ($audit, $row, $query): bool {
                $this->assertActiveForWrite($audit);
                $limited = $row !== null;
                (clone $query)->whereIn('status', ['pending', 'running'])->update(['status' => 'skipped', 'reason' => 'page_limit']);
                $audit->update(['stage' => 'images', 'error_code' => $limited ? 'page_limit' : null]);
                return true;
            });
        }
        $url = Crypt::decryptString($row->url);
        $decision = $this->robots->decide($audit->robots_policy ?? [], $url);
        if (!$decision['allowed']) {
            $this->updateDiscovery($audit, $row->id, ['status' => 'skipped', 'reason' => $decision['reason']]);
            return true;
        }
        $this->updateDiscovery($audit, $row->id, ['status' => 'running', 'updated_at' => now()]);
        $cached = DB::table('audit_pages')->where('audit_id', $audit->id)->where('final_url_hash', $row->url_hash)->where('status', 'completed')->whereNotNull('analysis')->first();
        $facts = $cached === null ? null : AuditRelationships::facts($cached->analysis);
        $result = $cached === null ? $this->fetch($audit, $url, 'html') : new FetchResult($url, $url, $cached->http_status, [], html: '');
        if ($result->errorCode === 'quota_denied') {
            throw new CrawlFailure('audit_budget');
        }
        $existing = DB::table('audit_pages')->where('audit_id', $audit->id)->where('url_hash', $row->url_hash)->first();
        $pageId = $existing->id ?? (string) Str::uuid();
        DB::transaction(function () use ($audit, $row, $url, $result, $pageId, $facts, $cached): void {
            $this->assertActiveForWrite($audit);
            $snapshot = new PageSnapshot($result->finalUrl, $result->httpStatus ?? 0, $result->headers, $result->html, $result->redirects, $audit->robots_state, $audit->sitemap_state, facts: $facts, network: $cached === null ? $result->observations : null);
            $analysis = $result->errorCode === null ? (new HtmlFacts())->get($snapshot) : null;
            if ($analysis !== null) {
                $analysis['ai_robots'] = (new \App\Modules\Checks\AEO\AiRobotsAnalysis())->page($audit->ai_robots_policy ?? [], $result->finalUrl);
                $analysis['llms'] = $audit->llms_analysis;
                if ($row->alternates !== null) {
                    $analysis['alternates'] = array_slice(array_values(array_unique([...$analysis['alternates'], ...AuditRelationships::facts($row->alternates)], SORT_REGULAR)), 0, 100);
                    $analysis = array_merge($analysis, (new Hreflang())->metrics($analysis['alternates']));
                }
                $analysis['final_url'] = $result->finalUrl;
                $analysis['redirect_count'] = count($result->redirects);
                $analysis['initial_status'] = $result->redirects[0]['status'] ?? $result->httpStatus;
                $snapshot = new PageSnapshot($result->finalUrl, $result->httpStatus ?? 0, $result->headers, '', $result->redirects, $audit->robots_state, $audit->sitemap_state, facts: $analysis);
            }
            DB::table('audit_pages')->updateOrInsert(['id' => $pageId], [
                'audit_id' => $audit->id, 'url' => Crypt::encryptString($url), 'url_hash' => $row->url_hash, 'source' => $row->source, 'depth' => $row->depth,
                'status' => $result->errorCode === null ? 'completed' : 'failed', 'error_code' => $result->errorCode,
                'http_status' => $result->httpStatus, 'content_hash' => $result->errorCode === null ? ($cached->content_hash ?? hash('sha256', $result->html)) : null,
                'final_url_hash' => $result->errorCode === null ? hash('sha256', $result->finalUrl) : null,
                'analysis' => $analysis === null ? null : Crypt::encryptString(json_encode($analysis, JSON_THROW_ON_ERROR)),
                'robots_status' => 'robots_allow', 'fetched_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach ((new PackageCatalog())->rules($audit->categories) as $rule) {
                $check = $rule->evaluate($snapshot);
                if ($result->errorCode !== null) {
                    $check = new CheckResult($check->ruleId, $check->category, CheckStatus::Unavailable, Severity::Informational, $url, null, ['reason' => $result->errorCode], 'Obsah nebylo možné bezpečně získat; kontrola nebyla provedena.', null, $audit->rules_version, $rule->name);
                }
                $this->results->check($audit, $pageId, $check);
            }
            DB::table('audit_discovered_urls')->where('id', $row->id)->update(['status' => $result->errorCode === null ? 'completed' : 'failed', 'reason' => $result->errorCode, 'updated_at' => now()]);
            $audit->update(['pages_processed' => DB::table('audit_pages')->where('audit_id', $audit->id)->count()]);
            if ($cached === null && $result->errorCode === null && $result->httpStatus < 400) {
                try {
                    app(\App\Modules\Browser\BrowserTasks::class)->enqueue($audit, $pageId, $result->finalUrl, $result->html);
                } catch (\Throwable) {
                    // Neprovedená volitelná větev neruší platné HTTP kontroly.
                }
            }
            if ($result->errorCode === null && $result->httpStatus < 400) {
                foreach ($analysis['link_targets'] as $href) {
                    DB::table('audit_links')->insertOrIgnore(['audit_page_id' => $pageId, 'target_hash' => hash('sha256', $href)]);
                    $this->discovery->add($audit, $href, $result->finalUrl, 'html_link', $row->depth + 1);
                }
                foreach ($analysis['image_targets'] as $src) {
                    $this->discovery->add($audit, $src, $result->finalUrl, 'image', 0, 'image');
                }
                foreach ($analysis['alternates'] as $a) {
                    if ($a['url'] !== null && $a['valid_code']) {
                        $this->discovery->add($audit, $a['url'], $result->finalUrl, 'hreflang', $row->depth + 1);
                    }
                }
            }
        });
        return true;
    }

    private function assertActiveForWrite(Audit $audit): void
    {
        Audit::whereKey($audit->id)->lockForUpdate()->firstOrFail();
        $audit->refresh();
        if (in_array($audit->status, AuditLifecycle::TERMINAL, true) || $audit->expires_at->isPast() || !app(\App\Modules\Manual\ManualRegistry::class)->allowsAudit($audit)) {
            throw new CrawlFailure('audit_cancelled');
        }
    }

    /** @param array<string, mixed> $values */
    private function updateDiscovery(Audit $audit, string $id, array $values): void
    {
        DB::transaction(function () use ($audit, $id, $values): void {
            $this->assertActiveForWrite($audit);
            DB::table('audit_discovered_urls')->where('audit_id', $audit->id)->where('id', $id)->update($values);
        });
    }

    private function imageStep(Audit $audit): bool
    {
        $row = DB::table('audit_discovered_urls')->where('audit_id', $audit->id)->where('kind', 'image')->whereIn('status', ['pending', 'running'])->orderBy('id')->first();
        if ($row === null) {
            return DB::transaction(function () use ($audit): bool {
                $this->assertActiveForWrite($audit);
                $this->knownBrokenLinks($audit);
                $this->relationships->evaluate($audit);
                $errors = DB::table('audit_pages')->where('audit_id', $audit->id)->where('status', 'failed')->exists();
                $status = $audit->pages_processed === 0 ? 'failed' : ($audit->error_code !== null || $errors ? 'partial' : 'completed');
                if (!app(\App\Modules\Browser\BrowserTasks::class)->await($audit, $status, $audit->error_code)) {
                    $this->lifecycle->finish($audit, $status, $audit->error_code);
                }
                return false;
            });
        }
        $url = Crypt::decryptString($row->url);
        if (!$this->robots->decide($audit->robots_policy ?? [], $url)['allowed']) {
            $this->updateDiscovery($audit, $row->id, ['status' => 'skipped', 'reason' => 'robots_disallow']);
            return true;
        }
        $this->updateDiscovery($audit, $row->id, ['status' => 'running']);
        $result = $this->fetch($audit, $url, 'image');
        if ($result->errorCode === 'quota_denied') {
            throw new CrawlFailure('audit_budget');
        }
        $this->updateDiscovery($audit, $row->id, ['status' => $result->errorCode === null ? 'completed' : 'failed', 'http_status' => $result->httpStatus, 'fetch_error' => $result->errorCode]);
        return true;
    }

    private function knownBrokenLinks(Audit $audit): void
    {
        if (!in_array('links.known_broken', (new PackageCatalog())->ids($audit->categories), true)) {
            return;
        }
        $pages = DB::table('audit_pages')->where('audit_id', $audit->id)->get();
        foreach ($pages as $page) {
            if ($page->status === 'failed') {
                continue;
            }
            $targets = DB::table('audit_links')->where('audit_page_id', $page->id)->pluck('target_hash')->all();
            $known = $pages->filter(static fn ($target): bool => in_array($target->url_hash, $targets, true) && $target->http_status !== null);
            $bad = $known->filter(static fn ($target): bool => $target->http_status >= 400)->count();
            foreach ($this->rules->all() as $rule) {
                if ($rule->id() === 'links.known_broken') {
                    $snapshot = new PageSnapshot(Crypt::decryptString($page->url), $page->http_status ?? 0, [], '', knownLinks: ['known_broken_links' => $bad, 'known_targets' => $known->count(), 'unverified_targets' => count($targets) - $known->count()]);
                    $this->results->check($audit, $page->id, $rule->evaluate($snapshot));
                }
            }
        }
    }
}
