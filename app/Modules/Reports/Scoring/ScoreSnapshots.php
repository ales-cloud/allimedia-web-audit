<?php

declare(strict_types=1);

namespace App\Modules\Reports\Scoring;

use App\Modules\Audit\Audit;
use App\Modules\Audit\PackageCatalog;
use Illuminate\Support\Facades\DB;

final class ScoreSnapshots
{
    /** @return array<string, array<string, mixed>> */
    public function forAudit(Audit $audit): array
    {
        return DB::transaction(function () use ($audit): array {
            $current = Audit::whereKey($audit->id)->lockForUpdate()->firstOrFail();
            if (!in_array($current->status, ['completed', 'partial'], true) || $current->expires_at->isPast()) {
                return [];
            }
            $pages = DB::table('audit_pages')->where('audit_id', $current->id)->count();
            $methodology = config('scoring');
            $created = false;
            foreach ($current->categories as $category) {
                if (DB::table('audit_scores')->where('audit_id', $current->id)->where('category', $category)->exists()) {
                    continue;
                }
                $rows = DB::table('audit_checks')->where('audit_id', $current->id)->whereIn('rule_key', app(PackageCatalog::class)->ids([$category]))->get()->all();
                $score = app(ScoreCalculator::class)->calculate($rows, $category, $pages, $methodology);
                DB::table('audit_scores')->insert(['audit_id' => $current->id, 'category' => $category, 'value' => $score['value'],
                    'relevant_checks' => $score['evaluated_rules'], 'score_version' => $methodology['version'], 'source_hash' => $score['source_hash'],
                    'methodology' => json_encode($methodology, JSON_THROW_ON_ERROR), 'breakdown' => json_encode($score, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
                $created = true;
            }
            if ($created) {
                $versions = DB::table('audit_scores')->where('audit_id', $current->id)->distinct()->pluck('score_version');
                $current->update(['score_version' => $versions->count() === 1 ? $versions->first() : 'mixed']);
            }
            $scores = [];
            foreach (DB::table('audit_scores')->where('audit_id', $current->id)->whereIn('category', $current->categories)->get() as $row) {
                $scores[$row->category] = $row->breakdown === null ? ['value' => null, 'version' => $row->score_version, 'coverage' => null, 'skipped' => [], 'influences' => [], 'evaluated_rules' => 0, 'skipped_rules' => 0]
                    : json_decode($row->breakdown, true, 64, JSON_THROW_ON_ERROR);
                $scores[$row->category]['calculated_at'] = $row->created_at;
            }
            return $scores;
        });
    }
}
