<?php

declare(strict_types=1);

namespace App\Modules\Integrations\AI;

use Illuminate\Support\Facades\DB;

final class AiSettings
{
    public function current(): \stdClass
    {
        DB::table('ai_settings')->insertOrIgnore(['id' => 1, 'created_at' => now(), 'updated_at' => now()]);
        return DB::table('ai_settings')->where('id', 1)->firstOrFail();
    }

    /** @param array<string, mixed> $values */
    public function update(array $values): void
    {
        if (($values['api_enabled'] ?? false) || ($values['mode'] ?? 'manual') !== 'manual') {
            throw new AiFailure('paid_calls_disabled');
        }
        $this->current();
        DB::transaction(function () use ($values): void {
            DB::table('ai_settings')->where('id', 1)->lockForUpdate()->firstOrFail();
            DB::table('ai_settings')->where('id', 1)->update(array_intersect_key($values, array_flip(['monthly_limit', 'daily_budget', 'audit_limit', 'call_limit', 'max_tokens', 'max_calls', 'daily_limit', 'model'])) + ['api_enabled' => false, 'mode' => 'manual', 'provider' => 'openai', 'updated_at' => now()]);
        });
    }
}
