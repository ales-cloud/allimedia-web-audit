<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Integrations\AI\AiSettings;
use App\Modules\Integrations\AI\UsdAmount;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;

final class AiSettingsController
{
    public function show(AiSettings $settings): \Illuminate\Contracts\View\View
    {
        return view('admin.ai-settings', ['settings' => $settings->current(), 'budget' => DB::table('ai_budget_months')->where('month', now('UTC')->format('Y-m'))->first(),
            'dayBudget' => DB::table('ai_budget_days')->where('day', now('UTC')->format('Y-m-d'))->first(),
            'history' => DB::table('ai_analyses')->orderByDesc('created_at')->paginate(20)]);
    }

    public function update(Request $request, AiSettings $settings): \Illuminate\Http\RedirectResponse
    {
        $input = $request->validate(['api_enabled' => ['nullable', 'boolean'], 'mode' => ['required', 'in:manual'],
            'monthly_limit' => ['required', 'regex:/^(0|[1-9][0-9]{0,6})(?:\.[0-9]{1,6})?$/D'],
            'daily_budget' => ['required', 'regex:/^(0|[1-9][0-9]{0,6})(?:\.[0-9]{1,6})?$/D'],
            'audit_limit' => ['required', 'regex:/^(0|[1-9][0-9]{0,6})(?:\.[0-9]{1,6})?$/D'],
            'call_limit' => ['required', 'regex:/^(0|[1-9][0-9]{0,6})(?:\.[0-9]{1,6})?$/D'],
            'max_tokens' => ['required', 'integer', 'min:1', 'max:1000000'], 'max_calls' => ['required', 'integer', 'min:1', 'max:100'],
            'daily_limit' => ['required', 'integer', 'min:0', 'max:10000'], 'mfa_code' => ['required', 'digits:6']]);
        if ($request->boolean('api_enabled')) {
            throw ValidationException::withMessages(['api_enabled' => 'Placené API není v této fázi dostupné.']);
        }
        $secret = Crypt::decrypt($request->user()->two_factor_secret);
        if (!is_string($secret) || !app(TwoFactorAuthenticationProvider::class)->verify($secret, $input['mfa_code'])) {
            throw ValidationException::withMessages(['mfa_code' => 'Aktuální MFA kód není platný.']);
        }
        unset($input['mfa_code']);
        foreach (['monthly_limit', 'daily_budget', 'audit_limit', 'call_limit'] as $key) {
            $input[$key] = UsdAmount::parse($input[$key]);
        }
        $settings->update($input);
        DB::table('admin_audit_logs')->insert(['user_id' => $request->user()->id, 'action' => 'ai.settings.updated', 'correlation_id' => (string) \Illuminate\Support\Str::uuid(), 'created_at' => now()]);
        return redirect()->route('admin.ai.settings')->with('status', 'Limity byly uložené. API zůstává vypnuté.');
    }
}
