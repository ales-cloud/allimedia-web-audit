<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\InfrastructureProbe;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Mail\Message;
use Illuminate\Support\Str;
use Throwable;

final class InfrastructureCheck extends Command
{
    protected $signature = 'app:check-infrastructure';

    protected $description = 'Ověří PostgreSQL, Redis, skutečnou frontu a lokální SMTP.';

    public function handle(): int
    {
        try {
            DB::select('SELECT 1');
            $this->info('PostgreSQL: OK');
            $id = (string) Str::uuid();
            $key = 'probe:'.$id;
            Cache::store('redis')->put($key, false, 60);
            $this->info('Redis: OK');
            InfrastructureProbe::dispatch($id)->onConnection('redis');
            for ($attempt = 0; $attempt < 150; $attempt++) {
                if (Cache::store('redis')->get($key) === true) {
                    break;
                }
                usleep(100_000);
            }
            if (Cache::store('redis')->pull($key) !== true) {
                $this->error('Fronta nezpracovala zkušební úlohu do 15 sekund.');
                return self::FAILURE;
            }
            $this->info('Fronta Horizon: OK (úloha zpracována samostatným workerem)');
            if (config('mail.default') !== 'smtp' || config('mail.mailers.smtp.host') !== 'mailpit') {
                $this->error('SMTP test je povolen pouze pro lokální Mailpit.');
                return self::FAILURE;
            }
            Mail::raw('Lokální zkouška infrastruktury Allimedia.', function (Message $message): void {
                $message->to('probe@example.test')->subject('Lokální zkouška infrastruktury');
            });
            $this->info('Lokální SMTP Mailpit: OK');

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('Ověření infrastruktury selhalo. Zkontrolujte stav kontejnerů; citlivé detaily se nevypisují.');
            return self::FAILURE;
        }
    }
}
