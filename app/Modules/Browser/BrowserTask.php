<?php

declare(strict_types=1);

namespace App\Modules\Browser;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUuids;

/**
 * @property array<string, mixed>|null $input
 * @property array<string, mixed>|null $resources
 * @property \Carbon\CarbonImmutable $deadline_at
 * @property \Carbon\CarbonImmutable|null $lease_until
 * @property \Carbon\CarbonImmutable|null $started_at
 * @property \Carbon\CarbonImmutable|null $finished_at
 * @property \Carbon\CarbonImmutable|null $dispatched_at
 */
final class BrowserTask extends Model
{
    use HasUuids;

    public const ACTIVE = ['queued', 'preparing', 'rendering', 'performance', 'accessibility', 'screenshot', 'saving'];
    public const TERMINAL = ['completed', 'failed', 'cancelled', 'expired'];
    public const PHASES = ['preparing', 'rendering', 'performance', 'accessibility', 'screenshot', 'saving'];

    protected $guarded = ['id'];
    protected $hidden = ['input', 'fence'];

    protected function casts(): array
    {
        return ['input' => 'encrypted:array', 'resources' => 'array', 'attempts' => 'integer', 'priority' => 'integer', 'dispatches' => 'integer', 'deadline_at' => 'immutable_datetime',
            'lease_until' => 'immutable_datetime', 'heartbeat_at' => 'immutable_datetime', 'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime', 'dispatched_at' => 'immutable_datetime'];
    }
}
