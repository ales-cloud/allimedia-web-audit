<?php

declare(strict_types=1);

namespace App\Modules\Audit;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property array<string, mixed> $scope
 * @property list<string> $categories
 * @property array<string, mixed>|null $robots_policy
 * @property \Carbon\CarbonImmutable|null $started_at
 * @property \Carbon\CarbonImmutable|null $heartbeat_at
 * @property \Carbon\CarbonImmutable|null $expires_at
 * @property \Carbon\CarbonImmutable|null $completed_at
 */
final class Audit extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected $hidden = ['public_token_hash', 'normalized_url', 'report_token', 'robots_policy', 'ai_robots_policy', 'llms_analysis', 'request_fingerprint'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'normalized_url' => 'encrypted',
            'report_token' => 'encrypted',
            'robots_policy' => 'encrypted:array',
            'ai_robots_policy' => 'encrypted:array',
            'llms_analysis' => 'encrypted:array',
            'started_at' => 'immutable_datetime',
            'heartbeat_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
            'categories' => 'array',
            'initial_packages' => 'array',
            'public_preview_enabled' => 'boolean',
            'scope' => 'array',
            'completed_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'email_verified_at' => 'immutable_datetime',
        ];
    }
}
