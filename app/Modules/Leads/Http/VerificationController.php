<?php

declare(strict_types=1);

namespace App\Modules\Leads\Http;

use App\Modules\Leads\ReportVerification;
use App\Modules\Reports\Http\ReportAudience;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class VerificationController
{
    public function request(string $token, Request $request, ReportVerification $verification): RedirectResponse
    {
        $audit = ReportAudience::audit($request);
        abort_unless($audit->public_preview_enabled, 404);
        $data = $request->validate(['email' => ['required', 'string', 'email:rfc', 'max:254'],
            'marketing_consent' => ['sometimes', 'boolean'], 'website' => ['nullable', 'max:0']]);
        $verification->request($audit, $data['email'], $request->boolean('marketing_consent'), (string) $request->ip());
        return redirect()->route('report.show', $token)->with('status', ReportVerification::MESSAGE);
    }

    public function show(string $token, ReportVerification $verification): View
    {
        // GET nespotřebuje token; případně ukáže pouze znění zamýšleného souhlasu, ne identitu.
        return view('public.confirm', ['token' => $token, 'purpose' => 'report', 'consent' => $verification->consent($token)]);
    }

    public function confirm(string $token, Request $request, ReportVerification $verification): RedirectResponse|\Illuminate\Http\Response
    {
        $request->validate(['confirm_marketing_consent' => ['sometimes', 'boolean'], 'consent_version' => ['nullable', 'string', 'max:64']]);
        $audit = $verification->confirm($token, $request);
        if ($audit === null) {
            return response()->view('public.invalid-link', [], 410);
        }
        return redirect()->route('report.show', $audit->report_token)->with('status', 'E-mail je ověřený. Úplný report je v tomto prohlížeči odemčený.');
    }

    public function forget(string $token, Request $request): RedirectResponse
    {
        $audit = ReportAudience::audit($request);
        $grant = $request->session()->pull('report_grants.'.$audit->id);
        if (is_string($grant)) {
            \Illuminate\Support\Facades\DB::table('report_access_grants')->where('audit_id', $audit->id)->where('token_hash', \App\Modules\Reports\ReportToken::hash($grant))->delete();
        }
        return redirect()->route('report.show', $token);
    }
}
