<?php

declare(strict_types=1);

namespace App\Modules\Manual;

use App\Models\User;
use App\Modules\Security\RegistrableDomain;
use App\Modules\Security\UrlNormalizer;
use App\Modules\Security\UrlSafetyPolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class ManualApproval
{
    public const AUTHORITIES = ['own' => 'Vlastní web', 'consent' => 'Výslovný souhlas vlastníka', 'legal' => 'Jiný doložený právní důvod'];

    /** @return array<string, mixed> */
    public function target(ManualRequest $request): array
    {
        $url = app(UrlNormalizer::class)->normalize('https://'.$request->domain.'/');
        app(UrlSafetyPolicy::class)->assertAllowed($url, $url->host);
        return ['url' => $url->value, 'hostname' => $url->host, 'registered_domain' => app(RegistrableDomain::class)->resolve($url->host),
            'packages' => $request->packages, 'max_pages' => config('audit_pipeline.max_pages'), 'max_depth' => config('audit_pipeline.max_depth'),
            'max_seconds' => config('audit_pipeline.max_seconds'), 'max_requests' => config('audit_pipeline.max_requests'), 'max_bytes' => config('audit_pipeline.max_bytes'),
            'max_concurrent' => config('audit_pipeline.max_concurrent'), 'domain_hour' => config('audit_pipeline.domain_hour'),
            'host_minute' => config('audit_pipeline.host_minute'), 'server_minute' => config('audit_pipeline.server_minute'), 'methods' => ['GET', 'HEAD'],
            'browser' => (bool) config('browser_audit.enabled'), 'browser_live' => (bool) config('browser_audit.live_enabled'),
            'external_hosts' => config('browser_audit.external_resource_hosts'), 'rules_version' => config('audit_pipeline.rules_version'),
            'psl_sha256' => hash_file('sha256', resource_path('data/public_suffix_list.dat'))];
    }

    public function hash(ManualRequest $request): string
    {
        return hash('sha256', json_encode($this->target($request), JSON_THROW_ON_ERROR));
    }

    public function approve(ManualRequest $request, User $owner, string $kind, string $evidence): void
    {
        app(ManualWorkflow::class)->authorize($request, $owner);
        Validator::make(['kind' => $kind, 'evidence' => $evidence], ['kind' => ['required', 'in:own,consent,legal'], 'evidence' => ['required', 'string', 'min:10', 'max:1000']])->validate();
        abort_if(strlen($evidence) > 2000, 422);
        DB::transaction(function () use ($request, $owner, $kind, $evidence): void {
            ManualSource::whereKey($request->source_id)->lockForUpdate()->firstOrFail();
            $current = ManualRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
            app(ManualWorkflow::class)->authorize($current, $owner);
            abort_if($current->audit_id !== null, 409, 'Žádost již má audit. Rozsah nelze dodatečně změnit.');
            $current->update(['approval' => ['kind' => $kind, 'evidence' => $evidence, 'owner_id' => $owner->id, 'policy_hash' => $this->hash($current), 'target' => $this->target($current)], 'approved_at' => now()]);
            $this->event($current, 'approved');
        });
    }

    public function assertCurrent(ManualRequest $request, User $owner): void
    {
        $approval = $request->approval;
        abort_unless($request->approved_at !== null && $request->approved_at->greaterThan(now()->subMinutes(30)) && is_array($approval)
            && ($approval['owner_id'] ?? null) === $owner->id && hash_equals($this->hash($request), $approval['policy_hash'] ?? ''), 409, 'Nejprve schvalte cíl a doložené oprávnění. Schválení platí 30 minut a pouze pro nezměněné limity.');
    }

    public function reject(ManualRequest $request, User $owner, string $reason): void
    {
        app(ManualWorkflow::class)->authorize($request, $owner);
        abort_if(mb_strlen(trim($reason)) < 10 || strlen($reason) > 2000, 422, 'Uveďte stručný důvod odmítnutí.');
        DB::transaction(function () use ($request, $owner, $reason): void {
            ManualSource::whereKey($request->source_id)->lockForUpdate()->firstOrFail();
            $current = ManualRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
            app(ManualWorkflow::class)->authorize($current, $owner);
            abort_if($current->audit_id !== null, 409, 'Probíhající audit zrušte jeho vlastní akcí.');
            $current->update(['approval' => ['kind' => 'rejected', 'evidence' => $reason, 'owner_id' => $owner->id], 'approved_at' => null]);
            $this->event($current, 'rejected');
        });
    }

    public function event(ManualRequest $request, string $state): void
    {
        DB::table('manual_events')->insert(['manual_request_id' => $request->id, 'state' => $state, 'created_at' => now()]);
    }
}
