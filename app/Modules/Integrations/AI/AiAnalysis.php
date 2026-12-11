<?php

declare(strict_types=1);

namespace App\Modules\Integrations\AI;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

final class AiAnalysis extends Model
{
    use HasUuids;

    protected $table = 'ai_analyses';

    protected $guarded = ['*'];

    protected $hidden = ['request_id', 'request_fingerprint'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['estimated_cost' => 'integer', 'actual_cost' => 'integer', 'input_tokens' => 'integer', 'output_tokens' => 'integer',
            'completed_at' => 'immutable_datetime', 'retention_until' => 'immutable_datetime'];
    }
}
