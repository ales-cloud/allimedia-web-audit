<?php

declare(strict_types=1);

namespace App\Modules\Reports;

use App\Models\User;
use App\Modules\Audit\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ReportAccess
{
    public function owns(Audit $audit, ?User $user): bool
    {
        return $user !== null && $audit->user_id === $user->id;
    }

    public function canManage(Audit $audit, Request $request, bool $allowFixture = false): bool
    {
        return $this->administrator($request) && ($this->owns($audit, $request->user())
            || ($allowFixture && $audit->user_id === null && $audit->mode === 'fixture' && $audit->public_preview_enabled));
    }

    public function expired(Audit $audit): bool
    {
        return $audit->status === 'expired' || $audit->expires_at === null || $audit->expires_at->isPast();
    }

    private function administrator(Request $request): bool
    {
        if (!$request->hasSession()) {
            return false;
        }
        $user = $request->user();
        return $user instanceof User && $user->role === 'owner' && $user->two_factor_secret !== null && $user->two_factor_confirmed_at !== null
            && $request->session()->get('admin.mfa_verified') === true
            && hash_equals(hash('sha256', $user->id.'|'.$user->two_factor_secret), (string) $request->session()->get('admin.mfa_identity', ''));
    }

    public function full(Audit $audit, Request $request): bool
    {
        if ($this->canManage($audit, $request, allowFixture: true)) {
            return true;
        }
        $token = $request->session()->get('report_grants.'.$audit->id);
        if (!is_string($token) || !preg_match('/^[0-9a-f]{64}$/D', $token)) {
            return false;
        }
        return DB::table('report_access_grants')->join('leads', 'leads.id', '=', 'report_access_grants.lead_id')
            ->where('report_access_grants.audit_id', $audit->id)->where('leads.audit_id', $audit->id)
            ->whereNotNull('leads.verified_at')->where('leads.retention_until', '>', now())
            ->where('report_access_grants.token_hash', ReportToken::hash($token))->where('report_access_grants.expires_at', '>', now())->exists();
    }
}
