<?php

declare(strict_types=1);

namespace App\Modules\Integrations\AI;

use App\Modules\Audit\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class BudgetLedger
{
    /** @param array{version: string, input: int, output: int} $price */
    public function reserve(Audit $audit, string $mode, string $model, string $promptVersion, array $price, int $input, int $output, string $requestId, string $dataFingerprint = ''): \stdClass
    {
        app(AiSettings::class)->current();
        $fingerprint = hash_hmac('sha256', json_encode([$audit->id, $mode, $model, $promptVersion, $price, $input, $output, $dataFingerprint], JSON_THROW_ON_ERROR), config('app.key'));
        return DB::transaction(function () use ($audit, $mode, $model, $promptVersion, $price, $input, $output, $requestId, $fingerprint): \stdClass {
            // Jediný trvalý řádek serializuje rezervace i vyúčtování včetně přelomu měsíce.
            $settings = DB::table('ai_settings')->where('id', 1)->lockForUpdate()->firstOrFail();
            if (!in_array($mode, ['admin', 'automatic'], true) || !in_array($mode, config('ai.allowed_modes'), true) || !Str::isUuid($requestId)
                || app(PriceCatalog::class)->model($model) !== $price) {
                throw new AiFailure('invalid_request');
            }
            $prior = DB::table('ai_analyses')->where('request_id', $requestId)->first();
            if ($prior !== null) {
                if ($prior->request_fingerprint === null || !hash_equals($prior->request_fingerprint, $fingerprint)) {
                    throw new AiFailure('idempotency_conflict');
                }
                return $prior;
            }
            $current = Audit::whereKey($audit->id)->lockForUpdate()->firstOrFail();
            if ($current->expires_at->isPast() || !in_array($current->status, ['completed', 'partial'], true) || ($mode === 'automatic' && $current->email_verified_at === null)) {
                throw new AiFailure('audit_not_available');
            }
            $month = now('UTC')->format('Y-m');
            DB::table('ai_budget_months')->insertOrIgnore(['month' => $month]);
            $budget = DB::table('ai_budget_months')->where('month', $month)->lockForUpdate()->firstOrFail();
            $day = now('UTC')->format('Y-m-d');
            DB::table('ai_budget_days')->insertOrIgnore(['day' => $day]);
            $dayBudget = DB::table('ai_budget_days')->where('day', $day)->lockForUpdate()->firstOrFail();
            $cost = app(PriceCatalog::class)->cost($price, $input, $output);
            $calls = DB::table('ai_analyses')->where('audit_id', $audit->id)->whereNotIn('status', ['rejected', 'released']);
            $auditCost = (clone $calls)->selectRaw('COALESCE(SUM(COALESCE(actual_cost, estimated_cost)),0) AS total')->first()->total;
            $daily = DB::table('ai_analyses')->where('mode', 'automatic')->where('created_at', '>=', now('UTC')->startOfDay())->whereNotIn('status', ['rejected', 'released'])->count();
            $reason = match (true) {
                $input + $output > $settings->max_tokens => 'token_limit',
                $cost > $settings->call_limit => 'call_limit',
                $cost + $auditCost > $settings->audit_limit => 'audit_limit',
                $cost + $budget->spent + $budget->reserved > $settings->monthly_limit => 'monthly_limit',
                $cost + $dayBudget->spent + $dayBudget->reserved > $settings->daily_budget => 'daily_budget',
                (clone $calls)->count() >= $settings->max_calls => 'call_count_limit',
                $mode === 'automatic' && ((clone $calls)->where('mode', 'automatic')->exists() || $daily >= $settings->daily_limit) => 'daily_limit',
                default => null,
            };
            $id = (string) Str::uuid();
            DB::table('ai_analyses')->insert(['id' => $id, 'audit_id' => $audit->id, 'mode' => $mode, 'provider' => 'openai', 'model' => $model,
                'prompt_version' => $promptVersion, 'price_version' => $price['version'], 'month' => $month, 'budget_day' => $day, 'status' => $reason === null ? 'reserved' : 'rejected',
                'estimated_cost' => $cost, 'request_id' => $requestId, 'error_code' => $reason, 'request_fingerprint' => $fingerprint,
                'input_limit' => $input, 'output_limit' => $output, 'input_rate' => $price['input'], 'output_rate' => $price['output'],
                'retention_until' => now()->addDays(config('ai.analysis_retention_days')), 'created_at' => now(), 'updated_at' => now()]);
            if ($reason === null) {
                DB::table('ai_budget_months')->where('month', $month)->increment('reserved', $cost);
                DB::table('ai_budget_days')->where('day', $day)->increment('reserved', $cost);
            }
            return DB::table('ai_analyses')->where('id', $id)->firstOrFail();
        });
    }

    public function dispatch(string $id): bool
    {
        return DB::transaction(function () use ($id): bool {
            DB::table('ai_settings')->where('id', 1)->lockForUpdate()->firstOrFail();
            return DB::table('ai_analyses')->where('id', $id)->where('status', 'reserved')->update(['status' => 'dispatched', 'updated_at' => now()]) === 1;
        });
    }

    public function settle(string $id, int $actual, int $input, int $output): void
    {
        if ($actual < 0 || $actual > 1000000000000 || $input < 0 || $output < 0) {
            throw new AiFailure('invalid_usage');
        }
        DB::transaction(function () use ($id, $actual, $input, $output): void {
            DB::table('ai_settings')->where('id', 1)->lockForUpdate()->firstOrFail();
            $row = DB::table('ai_analyses')->where('id', $id)->lockForUpdate()->firstOrFail();
            if (!in_array($row->status, ['dispatched', 'unknown'], true)) {
                return;
            }
            DB::table('ai_budget_months')->where('month', $row->month)->decrement('reserved', $row->estimated_cost);
            DB::table('ai_budget_months')->where('month', $row->month)->increment('spent', $actual);
            if ($row->budget_day !== null) {
                DB::table('ai_budget_days')->where('day', $row->budget_day)->decrement('reserved', $row->estimated_cost);
                DB::table('ai_budget_days')->where('day', $row->budget_day)->increment('spent', $actual);
            }
            DB::table('ai_analyses')->where('id', $id)->update(['status' => 'completed', 'actual_cost' => $actual, 'input_tokens' => $input,
                'output_tokens' => $output, 'completed_at' => now(), 'updated_at' => now(), 'error_code' => $actual > $row->estimated_cost ? 'estimate_exceeded' : null]);
            if ($actual > $row->estimated_cost) {
                DB::table('ai_settings')->where('id', 1)->update(['api_enabled' => false, 'mode' => 'manual']);
            }
        });
    }

    public function fail(string $id, bool $definitelyNotBilled): void
    {
        DB::transaction(function () use ($id, $definitelyNotBilled): void {
            DB::table('ai_settings')->where('id', 1)->lockForUpdate()->firstOrFail();
            $row = DB::table('ai_analyses')->where('id', $id)->lockForUpdate()->firstOrFail();
            if (!in_array($row->status, ['reserved', 'dispatched'], true)) {
                return;
            }
            $release = $row->status === 'reserved' || $definitelyNotBilled;
            if ($release) {
                DB::table('ai_budget_months')->where('month', $row->month)->decrement('reserved', $row->estimated_cost);
                if ($row->budget_day !== null) {
                    DB::table('ai_budget_days')->where('day', $row->budget_day)->decrement('reserved', $row->estimated_cost);
                }
            }
            DB::table('ai_analyses')->where('id', $id)->update(['status' => $release ? 'released' : 'unknown',
                'error_code' => $release ? 'not_billed' : 'outcome_unknown', 'updated_at' => now()]);
        });
    }
}
