<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class PruneCrawler extends Command
{
    protected $signature = 'app:prune-crawler';

    protected $description = 'Uzavře přerušená získávání stránek a omezeně smaže stará provozní metadata.';

    public function handle(): int
    {
        DB::table('crawl_fetches')->where('status', 'running')->where('started_at', '<', now()->subMinutes(10))
            ->update(['status' => 'failed', 'error_code' => 'interrupted', 'finished_at' => now(), 'updated_at' => now()]);
        $ids = DB::table('crawl_fetches')->where('finished_at', '<', now()->subDays(30))->orderBy('finished_at')->limit(1000)->pluck('id');
        $deleted = DB::table('crawl_fetches')->whereIn('id', $ids)->delete();
        $this->info('Odstraněné staré záznamy crawleru: '.$deleted);
        return self::SUCCESS;
    }
}
