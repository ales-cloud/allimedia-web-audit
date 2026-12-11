<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Browser\BrowserControl;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

final class PdfHealth extends Command
{
    protected $signature = 'app:pdf-health';
    protected $description = 'Ověří privátní PDF renderer a heartbeat jeho oddělené fronty.';

    public function handle(): int
    {
        if (!config('pdf_reports.enabled')) {
            return self::FAILURE;
        }
        $heartbeat = filter_var(Cache::store('redis')->get('pdf:queue-heartbeat'), FILTER_VALIDATE_INT);
        $worker = (new BrowserControl(config('pdf_reports.socket')))->request('health');
        return $heartbeat !== false && $heartbeat <= time() && $heartbeat >= time() - 60 && ($worker['ok'] ?? false) === true && ($worker['sandbox'] ?? false) === true ? self::SUCCESS : self::FAILURE;
    }
}
