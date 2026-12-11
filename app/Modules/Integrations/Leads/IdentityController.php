<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Leads;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class IdentityController
{
    public function index(Request $request): \Illuminate\Contracts\View\View
    {
        return view('admin.leads-integration', ['identities' => IntegrationIdentity::where('user_id', $request->user()->id)->orderByDesc('created_at')->paginate(20)]);
    }

    public function create(Request $request): \Symfony\Component\HttpFoundation\Response
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:80']]);
        abort_if(IntegrationIdentity::where('user_id', $request->user()->id)->whereNull('revoked_at')->count() >= 5, 422);
        $secret = bin2hex(random_bytes(32));
        $identity = IntegrationIdentity::create(['user_id' => $request->user()->id, 'name' => $data['name'], 'secret' => $secret, 'expires_at' => now()->addDays(90)]);
        $this->log($request, 'leads.integration.created');
        // Jednorázový privátní soubor, nikdy tajemství v HTML nebo URL.
        return response(json_encode(['identity' => $identity->id, 'secret' => $secret, 'expires_at' => $identity->expires_at->toIso8601String()], JSON_THROW_ON_ERROR))
            ->header('Content-Type', 'application/octet-stream')->header('Content-Disposition', 'attachment; filename="allimedia-leads-credentials.json"')
            ->header('Cache-Control', 'private, no-store')->header('X-Content-Type-Options', 'nosniff');
    }

    public function revoke(Request $request, IntegrationIdentity $identity): \Illuminate\Http\RedirectResponse
    {
        abort_unless($identity->user_id === $request->user()->id, 404);
        $identity->update(['revoked_at' => now()]);
        $this->log($request, 'leads.integration.revoked');
        return redirect()->route('admin.leads-integration');
    }

    private function log(Request $request, string $action): void
    {
        DB::table('admin_audit_logs')->insert(['user_id' => $request->user()->id, 'action' => $action, 'correlation_id' => (string) Str::uuid(), 'created_at' => now()]);
    }
}
