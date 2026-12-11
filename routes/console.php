<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

Schedule::call(fn () => Cache::store('redis')->put('scheduler:heartbeat', time(), 180))
    ->name('scheduler-heartbeat')->everyMinute();
Schedule::command('horizon:snapshot')->everyFiveMinutes();
Schedule::command('app:prune-crawler')->hourly()->withoutOverlapping();
Schedule::command('app:maintain-audits')->everyMinute()->withoutOverlapping();
Schedule::command('app:operations-check')->everyMinute()->withoutOverlapping();
Schedule::call(fn () => app(\App\Modules\Manual\ManualRegistry::class)->prune())->name('manual-retention')->hourly()->withoutOverlapping();

\Illuminate\Support\Facades\Artisan::command('app:manual-recover {source} {backup_created_at}', function (): void {
    abort_unless(app()->environment(['local', 'testing']), 403);
    $source = \App\Modules\Manual\ManualSource::findOrFail($this->argument('source'));
    app(\App\Modules\Manual\ManualRegistry::class)->recover($source, (string) $this->argument('backup_created_at'));
    $this->info('Výmazy sladěné s obnovenou SQL zálohou. Nejnovější nezávislý registr zachovaný.');
})->purpose('Explicitní obnova ručních výmazů po SQL záloze nejvýše sedm dní staré.');
