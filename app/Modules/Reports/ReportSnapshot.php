<?php

declare(strict_types=1);

namespace App\Modules\Reports;

use App\Modules\Audit\Audit;
use Illuminate\Support\Facades\DB;

final class ReportSnapshot
{
    public function hash(Audit $audit): string
    {
        return hash('sha256', json_encode([
            $audit->id, $audit->status, $audit->categories, $audit->completed_at, $audit->rules_version,
            DB::table('audit_checks')->where('audit_id', $audit->id)->orderBy('id')->get(),
            DB::table('audit_pages')->where('audit_id', $audit->id)->orderBy('id')->get(),
            DB::table('audit_scores')->where('audit_id', $audit->id)->orderBy('category')->get(),
            DB::table('browser_tasks')->where('audit_id', $audit->id)->orderBy('id')->get(['id', 'status', 'error_code', 'finished_at']),
            DB::table('browser_sessions')->where('audit_id', $audit->id)->orderBy('id')->get(),
            DB::table('audit_assets')->where('audit_id', $audit->id)->whereNotNull('browser_session_id')->orderBy('id')->get(),
        ], JSON_THROW_ON_ERROR));
    }
}
