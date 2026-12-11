<?php

declare(strict_types=1);

namespace App\Modules\Leads\Http;

use App\Modules\Leads\PrivacyErasure;
use App\Modules\Leads\ReportVerification;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class PrivacyController
{
    public function request(Request $request, PrivacyErasure $privacy): RedirectResponse
    {
        $data = $request->validate(['email' => ['required', 'string', 'email:rfc', 'max:254'], 'website' => ['nullable', 'max:0']]);
        $privacy->request($data['email'], (string) $request->ip());
        return redirect()->route('privacy')->with('status', ReportVerification::MESSAGE);
    }

    public function show(string $token): View
    {
        return view('public.confirm', ['token' => $token, 'purpose' => 'erasure']);
    }

    public function confirm(string $token, PrivacyErasure $privacy): \Illuminate\Http\Response
    {
        if (!$privacy->confirm($token)) {
            return response()->view('public.invalid-link', [], 410);
        }
        return response()->view('public.erased');
    }
}
