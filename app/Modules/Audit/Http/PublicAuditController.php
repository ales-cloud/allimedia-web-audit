<?php

declare(strict_types=1);

namespace App\Modules\Audit\Http;

use App\Modules\Audit\CategoryRegistry;
use App\Modules\Audit\FixtureAudit;
use App\Modules\Audit\PublicAuditInput;
use App\Modules\Security\ProtectedDomainPolicy;
use App\Modules\Security\UrlNormalizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class PublicAuditController
{
    public function store(Request $request, CategoryRegistry $categories, UrlNormalizer $normalizer, ProtectedDomainPolicy $policy): JsonResponse
    {
        $data = $request->validate(['url' => ['required', 'string', 'max:2048'],
            'categories' => PublicAuditInput::CATEGORIES, 'website' => ['nullable', 'string', 'max:0']]);
        Validator::make(['categories' => $data['categories']], ['categories.*' => PublicAuditInput::items($categories->available())])->validate();
        try {
            $url = $normalizer->normalize($data['url']);
            $policy->assertPublicAllowed($url);
        } catch (\InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['url' => $exception->getMessage()]);
        }
        $fingerprint = hash_hmac('sha256', $request->session()->getId().'|'.$url->value.'|'.implode(',', $data['categories']), config('app.key'));
        Cache::add('public-submission:'.$fingerprint, true, 60);
        // Záměrně žádný dispatch ani volání interního lifecycle, bez ohledu na přepínače.
        return response()->json(['message' => 'Veřejné spouštění auditů připravujeme. Žádný sken nebyl spuštěn.'], 503, ['Retry-After' => '3600']);
    }

    public function fixture(Request $request, CategoryRegistry $categories, FixtureAudit $fixtures): RedirectResponse
    {
        abort_unless(FixtureAudit::enabled(), 404);
        $data = $request->validate(['categories' => PublicAuditInput::CATEGORIES,
            'request_key' => ['required', 'string', 'size:64'], 'website' => ['nullable', 'string', 'max:0']]);
        Validator::make(['categories' => $data['categories']], ['categories.*' => PublicAuditInput::items($categories->available())])->validate();
        $age = time() - (int) $request->session()->get('audit_form_issued_at', time());
        abort_unless(hash_equals((string) $request->session()->get('audit_request_key', ''), $data['request_key'])
            && $age >= 2 && $age <= 3600, 422, 'Obnovte formulář a zkuste to znovu.');
        $selected = $data['categories'];
        sort($selected);
        $fingerprint = hash_hmac('sha256', $data['request_key'].'|'.implode(',', $selected), config('app.key'));
        $audit = $fixtures->create($selected, $fingerprint);
        return redirect()->route('report.show', $audit->report_token);
    }
}
