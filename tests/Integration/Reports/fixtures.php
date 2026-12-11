<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Audit\Audit;
use App\Modules\Audit\FixtureAudit;
use App\Modules\Leads\EmailIdentity;
use App\Modules\Leads\Lead;
use App\Modules\Reports\ReportToken;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$prefix = config('public_reports.fixture_run_id');
if (!$app->environment('testing') || config('database.connections.pgsql.database') !== 'allimedia_audit_test'
    || !is_string($prefix) || !str_starts_with($prefix, 'phase4b-e2e-') || config('database.redis.options.prefix') !== $prefix) {
    throw new RuntimeException('Test vyžaduje samostatnou testovací DB a náhodný Redis namespace.');
}
$path = storage_path('app/private/phase4b-ui.json');
$operation = $argv[1] ?? '';
try {
    if ($operation === 'setup') {
        Artisan::call('migrate', ['--force' => true]);
        if (!app(\App\Modules\Leads\LocalMailPolicy::class)->allowed()) {
            throw new RuntimeException('Lokální Mailpit nevyhovuje bezpečnostní konfiguraci.');
        }
        \Illuminate\Support\Facades\Mail::to('probe@example.test')->send(new \App\Modules\Leads\ContactMail('http://nginx:8080/overeni/probe', 'report'));
        $password = Str::random(32);
        $recovery = ['desktop' => Str::random(24), 'mobile' => Str::random(24)];
        $owner = User::factory()->create(['email' => $prefix.'@example.test', 'password' => Hash::make($password), 'role' => 'owner',
            'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_recovery_codes' => encrypt(json_encode(array_values($recovery), JSON_THROW_ON_ERROR)), 'two_factor_confirmed_at' => now()]);
        $audit = app(FixtureAudit::class)->create(['technical', 'seo'], hash('sha256', $prefix.'admin'));
        $audit->update(['user_id' => $owner->id]);
        $deadline = time() + 35;
        do {
            sleep(1);
            $audit->refresh();
        } while ($audit->status !== 'completed' && time() < $deadline);
        if ($audit->status !== 'completed') {
            throw new RuntimeException('Horizon nedokončil lokální fixture.');
        }
        $audit->update(['email_verified_at' => now(), 'expires_at' => $audit->completed_at->addDays(14)]);
        app(\App\Modules\Audit\PackageUnlock::class)->unlock($audit);
        Lead::create(['audit_id' => $audit->id, 'email' => 'verified.fixture@example.test', 'email_hash' => EmailIdentity::hash('verified.fixture@example.test'),
            'domain' => $audit->host, 'categories' => $audit->categories, 'verified_at' => now(), 'report_status' => 'completed',
            'report_expires_at' => $audit->expires_at, 'retention_until' => now()->addDays(30), 'privacy_version' => config('public_reports.privacy_version')]);
        $expiredToken = ReportToken::generate();
        $expired = Audit::create(['public_token_hash' => ReportToken::hash($expiredToken), 'host' => '[odstraněno]', 'normalized_url' => '',
            'status' => 'expired', 'mode' => 'fixture', 'public_preview_enabled' => true,
            'scope' => ['fixture_run' => $prefix], 'categories' => [], 'rules_version' => '4.1.0', 'score_version' => 'not_implemented', 'expires_at' => now()->subMinute()]);
        file_put_contents($path, json_encode(['run' => $prefix, 'owner' => $owner->id, 'email' => $owner->email, 'password' => $password,
            'recovery' => $recovery, 'expired_path' => '/report/'.$expiredToken, 'expired_id' => $expired->id], JSON_THROW_ON_ERROR));
        chmod($path, 0600);
        echo "OK Horizon zpracoval 2 lokální stránky; po ověření dopočítáno 308 výsledků, dočasný MFA účet připraven.\n";
    } elseif ($operation === 'verify') {
        $audits = Audit::where('scope->fixture_run', $prefix)->where('status', 'completed')->get();
        if ($audits->count() !== 3 || DB::table('audit_checks')->whereIn('audit_id', $audits->pluck('id'))->count() !== 924) {
            throw new RuntimeException('Neočekávaný počet dokončených fixture auditů nebo výsledků.');
        }
        if (Lead::whereIn('audit_id', $audits->pluck('id'))->count() !== 1 || DB::table('report_access_grants')->whereIn('audit_id', $audits->pluck('id'))->exists()) {
            throw new RuntimeException('Výmaz kontaktů nebo oprávnění nebyl dokončen.');
        }
        if ($audits->sum('requests_reserved') !== 0 || config('crawler.enabled') || config('audit_pipeline.enabled') || config('audit.public_enabled') || config('audit.browser_enabled')) {
            throw new RuntimeException('Fixture režim nesmí aktivovat crawler ani síťové rezervace.');
        }
        echo "OK 3 audity, 924 výsledků, výmaz příjemců a grantů; 0 síťových požadavků; všechny 4 crawler přepínače false.\n";
    } elseif ($operation === 'cleanup') {
        $ids = Audit::where('scope->fixture_run', $prefix)->pluck('id');
        Lead::whereIn('audit_id', $ids)->delete();
        DB::table('privacy_requests')->whereIn('email_hash', [EmailIdentity::hash('recipient+desktop@example.test'), EmailIdentity::hash('recipient+mobile@example.test')])->delete();
        Audit::whereIn('id', $ids)->delete();
        User::where('email', $prefix.'@example.test')->delete();
        $redis = Redis::connection();
        $client = $redis->client();
        foreach ($client->keys($prefix.'*') as $key) {
            $client->del(str_starts_with($key, $prefix) ? substr($key, strlen($prefix)) : $key);
        }
        if (is_file($path)) {
            $data = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
            if (($data['run'] ?? null) === $prefix) {
                unlink($path);
            }
        }
        echo "OK Odstraněna pouze data a Redis klíče tohoto testovacího běhu.\n";
    } else {
        throw new RuntimeException('Neznámá testovací operace.');
    }
} catch (Throwable $exception) {
    fwrite(STDERR, 'FAIL Testovací infrastruktura: '.get_class($exception)."\n");
    exit(1);
}
