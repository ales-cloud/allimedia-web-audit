<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

final class BrowserHealth extends Command
{
    protected $signature = 'app:browser-health';
    protected $description = 'Ověří heartbeat důvěryhodného konzumenta browserové fronty.';

    public function handle(): int
    {
        $value = filter_var(Cache::store('redis')->get('browser:queue-heartbeat'), FILTER_VALIDATE_INT);
        return $value !== false && $value <= time() && $value >= time() - 60 ? self::SUCCESS : self::FAILURE;
    }
}
