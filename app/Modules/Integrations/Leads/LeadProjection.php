<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Leads;

use App\Modules\Audit\Audit;
use App\Modules\Leads\Lead;
use Illuminate\Support\Facades\DB;

final class LeadProjection
{
    /** @return array<string, mixed> */
    public function forLead(Lead $lead): array
    {
        $audit = $lead->audit_id === null ? null : Audit::find($lead->audit_id);
        $valid = $audit !== null && $audit->expires_at->isFuture() && in_array($audit->status, ['completed', 'partial'], true);
        $scores = [];
        $issues = [];
        $severe = null;
        if ($valid) {
            foreach (DB::table('audit_scores')->where('audit_id', $audit->id)->get(['category', 'value', 'score_version']) as $score) {
                $scores[$score->category] = ['value' => $score->value === null ? null : (float) $score->value, 'version' => $score->score_version];
            }
            $severe = DB::table('audit_checks')->where('audit_id', $audit->id)->whereIn('status', ['fail', 'warning'])->whereIn('severity', ['critical', 'high'])->count();
            // Přenášejí se jen standardizovaná ID, nikoli cizí obsah nebo technické důkazy.
            foreach (DB::table('audit_checks')->where('audit_id', $audit->id)->whereIn('status', ['fail', 'warning'])
                ->whereIn('severity', ['critical', 'high'])->orderBy('rule_key')->get(['rule_key', 'severity'])
                ->unique('rule_key')->take(6) as $check) {
                if (preg_match('/^[a-z0-9_.-]{1,120}$/D', $check->rule_key)) {
                    $issues[] = ['rule' => $check->rule_key, 'severity' => $check->severity];
                }
            }
        }
        return ['id' => $lead->id, 'email' => $lead->email, 'domain' => $lead->domain,
            'created_at' => $lead->created_at->toIso8601String(), 'verified_at' => $lead->verified_at->toIso8601String(),
            'retention_until' => $lead->retention_until->toIso8601String(),
            'consent' => ['version' => $lead->consent_version, 'granted_at' => $lead->consented_at?->toIso8601String(), 'marketing' => true],
            'audit' => ['id' => $lead->audit_id, 'status' => $valid ? $audit->status : 'expired',
                'completed_at' => $valid ? $audit->completed_at?->toIso8601String() : null,
                'expires_at' => $valid ? $audit->expires_at->toIso8601String() : null,
                'packages' => array_values(array_intersect($lead->categories, ['technical', 'seo', 'aeo'])),
                'scores' => $scores, 'severe_count' => $severe, 'issues' => $issues,
                'admin_path' => $valid ? '/admin/reports/'.$audit->id : null]];
    }
}
