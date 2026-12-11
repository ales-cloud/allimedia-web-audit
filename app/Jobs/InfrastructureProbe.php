<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

final class InfrastructureProbe implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $correlationId)
    {
    }

    public function handle(): void
    {
        Cache::store('redis')->put('probe:'.$this->correlationId, true, 60);
    }
}
