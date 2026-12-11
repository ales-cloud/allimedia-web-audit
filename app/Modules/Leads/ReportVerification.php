<?php

declare(strict_types=1);

namespace App\Modules\Leads;

use App\Modules\Audit\Audit;
use App\Modules\Reports\ReportToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ReportVerification
{
    public const MESSAGE = 'Pokud lze žádost zpracovat, obdržíte jednorázový ověřovací odkaz. Zkontrolujte svou schránku.';

    public function __construct(private ContactDelivery $delivery)
    {
    }

    public function request(Audit $audit, string $email, bool $marketing, string $ip): void
    {
        if (!$this->delivery->permitted($email, $ip, $audit->id)) {
            return;
        }
        $email = EmailIdentity::normalize($email);
        DB::transaction(function () use ($audit, $email, $marketing): void {
            $audit = Audit::whereKey($audit->id)->lockForUpdate()->firstOrFail();
            if (!$audit->public_preview_enabled || !in_array($audit->status, ['completed', 'partial'], true) || $audit->expires_at->isPast() || $audit->completed_at === null) {
                return;
            }
            $hash = EmailIdentity::hash($email);
            if (DB::table('suppression_list')->where('email_hash', $hash)->exists()) {
                return;
            }
            $lead = Lead::firstOrNew(['audit_id' => $audit->id, 'email_hash' => $hash]);
            $token = ReportToken::generate();
            $expires = now()->addMinutes(config('public_reports.verification_minutes'));
            $lead->fill(['email' => $email, 'domain' => $audit->host, 'categories' => $audit->categories,
                'report_status' => $audit->status, 'report_expires_at' => $audit->expires_at,
                'verification_token_hash' => ReportToken::hash($token), 'verification_expires_at' => $expires,
                'pending_marketing_consent' => $marketing,
                'pending_consent_version' => $marketing ? config('public_reports.consent_version') : null,
                'pending_consent_text' => $marketing ? config('public_reports.consent_text') : null]);
            if (!$lead->exists) {
                $lead->retention_until = now()->addHours(config('public_reports.unverified_lead_hours'))->toImmutable();
                $lead->privacy_version = config('public_reports.privacy_version');
            }
            $lead->save();
            ContactMessage::where('lead_id', $lead->id)->where('status', 'pending')->delete();
            $this->delivery->enqueue($email, $this->delivery->url('report.verify', $token), 'report', $expires, $lead->id);
        });
    }

    public function confirm(string $token, Request $request): ?Audit
    {
        if (!preg_match('/^[0-9a-f]{64}$/D', $token)) {
            return null;
        }
        $candidate = Lead::where('verification_token_hash', ReportToken::hash($token))->first();
        if ($candidate === null || $candidate->audit_id === null) {
            return null;
        }
        $grant = ReportToken::generate();
        $audit = DB::transaction(function () use ($candidate, $token, $grant, $request): ?Audit {
            $audit = Audit::whereKey($candidate->audit_id)->lockForUpdate()->first();
            $lead = Lead::whereKey($candidate->id)->lockForUpdate()->first();
            if ($audit === null || $lead === null || !$audit->public_preview_enabled || $audit->expires_at->isPast()
                || !in_array($audit->status, ['completed', 'partial'], true) || $audit->completed_at === null
                || $lead->verification_token_hash === null || !hash_equals($lead->verification_token_hash, ReportToken::hash($token))
                || $lead->verification_expires_at === null || $lead->verification_expires_at->isPast() || $lead->retention_until->isPast()) {
                return null;
            }
            $expires = $audit->completed_at->addDays(min(14, max(1, config('audit.verified_ttl_days'))));
            if ($expires->isPast()) {
                return null;
            }
            $audit->update(['email_verified_at' => $audit->email_verified_at ?? now(), 'expires_at' => $expires]);
            DB::table('browser_sessions')->where('audit_id', $audit->id)->where('expires_at', '>', now())->update(['expires_at' => $expires]);
            DB::table('audit_assets')->where('audit_id', $audit->id)->whereNotNull('browser_session_id')->where('expires_at', '>', now())->update(['expires_at' => $expires]);
            app(\App\Modules\Audit\PackageUnlock::class)->unlock($audit);
            $audit->refresh();
            $first = $lead->verified_at === null;
            $consent = $lead->pending_marketing_consent && !$lead->marketing_consent
                && $request->boolean('confirm_marketing_consent') && $request->input('consent_version') === $lead->pending_consent_version;
            $lead->fill(['verified_at' => $lead->verified_at ?? now(), 'verification_token_hash' => null,
                'verification_expires_at' => null, 'pending_marketing_consent' => false, 'report_expires_at' => $expires]);
            if ($consent) {
                $lead->fill(['marketing_consent' => true, 'consent_version' => $lead->pending_consent_version, 'consented_at' => now()]);
                DB::table('lead_consents')->insert(['id' => (string) Str::uuid(), 'lead_id' => $lead->id,
                    'version' => $lead->pending_consent_version, 'text' => $lead->pending_consent_text, 'source' => 'report_email_verification', 'granted_at' => now()]);
            }
            $lead->fill(['pending_consent_version' => null, 'pending_consent_text' => null]);
            if ($first || $consent) {
                $lead->retention_until = $lead->verified_at->addDays($lead->marketing_consent ? config('public_reports.marketing_lead_days') : config('public_reports.verified_lead_days'));
            }
            $lead->save();
            Lead::where('audit_id', $audit->id)->update(['report_expires_at' => $expires]);
            DB::table('report_access_grants')->where('lead_id', $lead->id)->delete();
            DB::table('report_access_grants')->insert(['id' => (string) Str::uuid(), 'audit_id' => $audit->id,
                'lead_id' => $lead->id, 'token_hash' => ReportToken::hash($grant), 'expires_at' => $expires, 'created_at' => now()]);
            ContactMessage::where('lead_id', $lead->id)->delete();
            return $audit;
        });
        if ($audit !== null) {
            $request->session()->regenerate();
            $request->session()->put('report_grants.'.$audit->id, $grant);
        }
        return $audit;
    }

    /** @return array{version: string, text: string}|null */
    public function consent(string $token): ?array
    {
        if (!preg_match('/^[0-9a-f]{64}$/D', $token)) {
            return null;
        }
        $lead = Lead::where('verification_token_hash', ReportToken::hash($token))->where('verification_expires_at', '>', now())->first();
        if ($lead === null || !$lead->pending_marketing_consent || $lead->pending_consent_text === null || $lead->pending_consent_version === null) {
            return null;
        }
        return ['version' => $lead->pending_consent_version, 'text' => $lead->pending_consent_text];
    }
}
