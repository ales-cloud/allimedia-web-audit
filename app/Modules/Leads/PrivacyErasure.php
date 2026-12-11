<?php

declare(strict_types=1);

namespace App\Modules\Leads;

use App\Modules\Audit\Audit;
use App\Modules\Reports\ReportToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PrivacyErasure
{
    public function __construct(private ContactDelivery $delivery)
    {
    }

    public function request(string $email, string $ip): void
    {
        if (!$this->delivery->permitted($email, $ip, 'erasure:'.EmailIdentity::hash($email))) {
            return;
        }
        DB::transaction(function () use ($email): void {
            $token = ReportToken::generate();
            $id = (string) Str::uuid();
            $expires = now()->addMinutes(config('public_reports.verification_minutes'));
            DB::table('privacy_requests')->insert(['id' => $id, 'email_hash' => EmailIdentity::hash($email),
                'token_hash' => ReportToken::hash($token), 'expires_at' => $expires, 'created_at' => now()]);
            $this->delivery->enqueue(EmailIdentity::normalize($email), $this->delivery->url('privacy.confirm', $token), 'erasure', $expires, privacyId: $id);
        });
    }

    public function confirm(string $token): bool
    {
        if (!preg_match('/^[0-9a-f]{64}$/D', $token)) {
            return false;
        }
        return DB::transaction(function () use ($token): bool {
            $challenge = DB::table('privacy_requests')->where('token_hash', ReportToken::hash($token))->lockForUpdate()->first();
            if ($challenge === null || now()->greaterThanOrEqualTo($challenge->expires_at)) {
                return false;
            }
            // Stejné pořadí zámků jako při ověřování reportu: nejprve audit, potom kontakt.
            $ids = Lead::where('email_hash', $challenge->email_hash)->whereNotNull('audit_id')->orderBy('audit_id')->pluck('audit_id');
            Audit::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            app(\App\Modules\Integrations\Leads\LeadJournal::class)->forget(Lead::where('email_hash', $challenge->email_hash)->pluck('id')->all());
            Lead::where('email_hash', $challenge->email_hash)->delete();
            DB::table('privacy_requests')->where('email_hash', $challenge->email_hash)->delete();
            return true;
        });
    }
}
