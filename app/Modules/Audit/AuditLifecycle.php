<?php

declare(strict_types=1);

namespace App\Modules\Audit;

use App\Jobs\AuditStep;
use App\Models\User;
use App\Modules\Reports\ReportToken;
use App\Modules\Security\RegistrableDomain;
use App\Modules\Security\UrlNormalizer;
use App\Modules\Security\UrlSafetyPolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AuditLifecycle
{
    public const TERMINAL = ['completed', 'partial', 'failed', 'cancelled', 'expired'];

    public function __construct(private AuditQuota $quota, private RegistrableDomain $domains, private UrlNormalizer $urls, private UrlSafetyPolicy $safety)
    {
    }

    /** @param list<string> $categories */
    public function create(User $owner, string $input, array $categories): Audit
    {
        abort_unless($owner->role === 'owner' && $owner->two_factor_confirmed_at !== null && $owner->two_factor_secret !== null, 403);
        abort_unless(config('crawler.enabled') && config('audit_pipeline.enabled'), 503, 'Interní audity jsou vypnuté.');
        abort_if($categories === [] || array_diff($categories, app(CategoryRegistry::class)->available()) !== [], 422, 'Zvolte dostupné oblasti auditu.');
        $url = $this->urls->normalize($input);
        $this->safety->assertAllowed($url, $url->host);
        $domain = $this->domains->resolve($url->host);
        $id = (string) Str::uuid();
        $this->quota->admit($id, $domain);
        $audit = new Audit();
        $audit->id = $id;
        $audit->registered_domain = $domain;
        try {
            return DB::transaction(function () use ($audit, $owner, $url, $categories): Audit {
                $token = ReportToken::generate();
                $audit->fill([
                    'user_id' => $owner->id, 'public_token_hash' => ReportToken::hash($token), 'report_token' => $token,
                    'host' => $url->host, 'normalized_url' => $url->value, 'status' => 'pending', 'mode' => 'internal',
                    'categories' => array_values(array_unique($categories)), 'scope' => ['hostname' => $url->host, 'max_pages' => config('audit_pipeline.max_pages'), 'max_depth' => config('audit_pipeline.max_depth'), 'psl_sha256' => hash_file('sha256', resource_path('data/public_suffix_list.dat')), 'browser_enabled' => config('browser_audit.enabled') && config('browser_audit.queue_enabled') && in_array('technical', $categories, true)],
                    'rules_version' => config('audit_pipeline.rules_version'), 'score_version' => 'not_implemented', 'expires_at' => now()->addHours(min(48, max(1, config('audit.anonymous_ttl_hours')))),
                    'started_at' => now(), 'heartbeat_at' => now(),
                ])->save();
                $this->event($audit, 'pending');
                $audit->update(['status' => 'queued']);
                $this->event($audit, 'queued');
                AuditStep::dispatch($audit->id)->afterCommit();
                return $audit;
            });
        } catch (\Throwable $exception) {
            $this->quota->release($audit);
            throw $exception;
        }
    }

    public function finish(Audit $audit, string $status, ?string $code = null): void
    {
        if (!in_array($status, self::TERMINAL, true)) {
            throw new \InvalidArgumentException('Neplatný koncový stav auditu.');
        }
        DB::transaction(function () use ($audit, $status, $code): void {
            $current = Audit::whereKey($audit->id)->lockForUpdate()->firstOrFail();
            if (in_array($current->status, self::TERMINAL, true) || $current->expires_at->isPast()) {
                return;
            }
            $current->update(['status' => $status, 'error_code' => $code, 'completed_at' => now(), 'cancelled_at' => $status === 'cancelled' ? now() : null,
                'expires_at' => now()->addHours(min(48, max(1, config('audit.anonymous_ttl_hours')))),
            ]);
            $this->event($current, $status);
            $this->quota->release($current);
        });
        $audit->refresh();
        app(\App\Modules\Browser\BrowserTasks::class)->stopAudit($audit->id);
    }

    public function event(Audit $audit, string $type): void
    {
        DB::table('audit_events')->insert(['audit_id' => $audit->id, 'correlation_id' => (string) Str::uuid(), 'type' => $type, 'data' => null, 'created_at' => now()]);
    }
}
