<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

final class SchedulerHealth extends Command
{
    protected $signature = 'app:scheduler-health';

    protected $description = 'Ověří čerstvý heartbeat plánovače.';

    public function handle(): int
    {
        $timestamp = filter_var(Cache::store('redis')->get('scheduler:heartbeat'), FILTER_VALIDATE_INT);
        if ($timestamp === false) {
            return self::FAILURE;
        }
        $age = time() - $timestamp;
        return $age >= 0 && $age < 130 ? self::SUCCESS : self::FAILURE;
    }
}
