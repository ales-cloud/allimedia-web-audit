<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Audit\Audit;
use App\Modules\Leads\EmailIdentity;
use App\Modules\Leads\Lead;
use App\Modules\Reports\ReportVocabulary;
use App\Modules\Security\UrlNormalizer;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class LeadController
{
    public function __invoke(Request $request, UrlNormalizer $urls): View
    {
        $data = $request->validate(['q' => ['nullable', 'string', 'max:254'],
            'status' => ['nullable', Rule::in(['completed', 'partial', 'failed', 'cancelled', 'expired'])],
            'verified' => ['nullable', Rule::in(['yes', 'no'])], 'marketing' => ['nullable', Rule::in(['yes', 'no'])],
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from']]);
        $audits = Audit::query()->where('user_id', $request->user()->id)
            ->orWhere(static fn ($query) => $query->whereNull('user_id')->where('mode', 'fixture')->where('public_preview_enabled', true));
        $query = Lead::whereIn('audit_id', $audits->select('id'));
        if (!empty($data['q'])) {
            $search = trim($data['q']);
            if (str_contains($search, '@')) {
                $query->where('email_hash', EmailIdentity::hash($search));
            } else {
                try {
                    $host = $urls->normalize(str_contains($search, '://') ? $search : 'https://'.$search)->host;
                    $query->where('domain', 'like', $host.'%');
                } catch (\InvalidArgumentException) {
                    $query->whereRaw('false');
                }
            }
        }
        if (!empty($data['status'])) {
            $query->where('report_status', $data['status']);
        }
        if (!empty($data['verified'])) {
            $data['verified'] === 'yes' ? $query->whereNotNull('verified_at') : $query->whereNull('verified_at');
        }
        if (!empty($data['marketing'])) {
            $query->where('marketing_consent', $data['marketing'] === 'yes');
        }
        foreach (['from' => '>=', 'to' => '<='] as $key => $operator) {
            if (!empty($data[$key])) {
                $date = CarbonImmutable::parse($data[$key], 'Europe/Prague');
                $query->where('created_at', $operator, ($key === 'to' ? $date->endOfDay() : $date)->utc());
            }
        }
        DB::table('admin_audit_logs')->insert(['user_id' => $request->user()->id, 'action' => 'leads.viewed', 'correlation_id' => (string) \Illuminate\Support\Str::uuid(), 'created_at' => now()]);
        return view('admin.leads', ['leads' => $query->select(['id', 'audit_id', 'email', 'domain', 'categories', 'verified_at', 'marketing_consent', 'consented_at', 'consent_version', 'privacy_version', 'report_status', 'report_expires_at', 'created_at', 'retention_until'])
            ->orderByDesc('created_at')->orderByDesc('id')->paginate(20)->withQueryString(), 'labels' => ReportVocabulary::STATES]);
    }
}
