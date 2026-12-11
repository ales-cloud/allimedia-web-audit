<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Audit\FixtureAudit;
use App\Modules\Integrations\AI\AiSettings;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class PhaseSixConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    public static function budgets(): array
    {
        return [['monthly_limit'], ['daily_budget']];
    }

    #[DataProvider('budgets')]
    public function test_dva_skutecne_soubezne_procesy_neprekroci_rozpocet(string $limit): void
    {
        Queue::fake();
        config(['public_reports.fixtures_enabled' => true]);
        $audit = app(FixtureAudit::class)->create(['technical', 'seo'], hash('sha256', (string) Str::uuid()));
        while (app(FixtureAudit::class)->step($audit->id)) {
        }
        app(AiSettings::class)->update(['monthly_limit' => 10000, 'daily_budget' => 10000, $limit => 2000, 'audit_limit' => 10000, 'call_limit' => 5000, 'max_tokens' => 10000, 'max_calls' => 5]);
        $processes = [];
        DB::beginTransaction();
        try {
            DB::table('ai_settings')->where('id', 1)->lockForUpdate()->firstOrFail();
            foreach ([1, 2] as $unused) {
                $process = new Process(
                    [PHP_BINARY, base_path('tests/Integration/AI/reserve.php'), $audit->id, (string) Str::uuid()],
                    base_path(),
                    ['APP_ENV' => 'testing', 'DB_DATABASE' => 'allimedia_audit_test', 'DB_URL' => '', 'CACHE_STORE' => 'array', 'MAIL_MAILER' => 'array', 'QUEUE_CONNECTION' => 'sync']
                );
                $process->setTimeout(20);
                $process->start();
                $processes[] = $process;
            }
            $deadline = microtime(true) + 8;
            do {
                usleep(20000);
                $ready = count(array_filter($processes, fn (Process $p): bool => str_contains($p->getOutput(), 'READY')));
            } while ($ready !== 2 && microtime(true) < $deadline);
            $this->assertSame(2, $ready, 'Oba nezávislé procesy musí čekat na stejný databázový zámek.');
            foreach ($processes as $process) {
                $this->assertTrue($process->isRunning());
            }
            DB::commit();
            foreach ($processes as $process) {
                $this->assertSame(0, $process->wait(), $process->getErrorOutput());
            }
            $this->assertSame(1, DB::table('ai_analyses')->where('status', 'reserved')->count());
            $this->assertSame(1, DB::table('ai_analyses')->where('error_code', $limit)->count());
            $this->assertSame(2000, DB::table('ai_budget_months')->value('reserved'));
            $this->assertSame(0, DB::table('ai_budget_months')->value('spent'));
            $this->assertSame(2000, DB::table('ai_budget_days')->value('reserved'));
            $this->assertSame(0, DB::table('ai_budget_days')->value('spent'));
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            foreach ($processes as $process) {
                $process->stop();
            }
        }
    }
}
